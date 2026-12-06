<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Aws\S3\Exception\S3Exception;
use Illuminate\Console\Command;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class VerifyStagingStorage extends Command
{
    protected $signature = 'usayd:verify-staging-storage';

    protected $description = 'Read-only staging S3 prefix listing permission probe; never prints object keys or credentials';

    public function handle(): int
    {
        $config = config('filesystems.disks.s3_private');

        if (! app()->environment('staging') || config('app.debug')
            || ! is_array($config)
            || ($config['driver'] ?? null) !== 's3'
            || ($config['root'] ?? null) !== 'staging/'
            || ($config['visibility'] ?? null) !== 'private'
            || ($config['region'] ?? null) !== 'eu-central-1'
            || ($config['bucket'] ?? null) !== 'usayd-academy'
            || ! empty($config['endpoint'])
            || ! empty($config['use_path_style_endpoint'])) {
            $this->error('FAIL: expected owner-approved staging-only S3 configuration and debug disabled.');

            return self::FAILURE;
        }

        try {
            $disk = Storage::disk('s3_private');
            if (! $disk instanceof AwsS3V3Adapter) {
                $this->error('FAIL: unexpected private storage adapter.');

                return self::FAILURE;
            }

            $client = $disk->getClient();
            $bucket = $config['bucket'];
            $client->listObjectsV2(['Bucket' => $bucket, 'Prefix' => 'staging/', 'MaxKeys' => 1]);
            $this->info('PASS: staging prefix listing permitted.');

            foreach (['production/', ''] as $prefix) {
                try {
                    $client->listObjectsV2(['Bucket' => $bucket, 'Prefix' => $prefix, 'MaxKeys' => 1]);
                    $this->error('FAIL: unexpected permission to list outside staging.');

                    return self::FAILURE;
                } catch (S3Exception $exception) {
                    if ($exception->getStatusCode() !== 403 || $exception->getAwsErrorCode() !== 'AccessDenied') {
                        $this->error('FAIL: expected explicit AWS AccessDenied; result inconclusive.');

                        return self::FAILURE;
                    }
                }
            }
        } catch (Throwable) {
            $this->error('FAIL: storage probe could not complete. Inspect configuration privately.');

            return self::FAILURE;
        }

        $this->info('PASS: production and bucket-root listing denied.');
        $this->warn('Listing-only evidence; object-level IAM permissions, encryption, public access and retention require separate verification.');

        return self::SUCCESS;
    }
}
