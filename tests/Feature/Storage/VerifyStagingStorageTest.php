<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use Aws\Command;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

final class VerifyStagingStorageTest extends TestCase
{
    private function configureStaging(): void
    {
        $this->app->instance('env', 'staging');
        config([
            'app.debug' => false,
            'filesystems.disks.s3_private.driver' => 's3',
            'filesystems.disks.s3_private.root' => 'staging/',
            'filesystems.disks.s3_private.visibility' => 'private',
            'filesystems.disks.s3_private.region' => 'eu-central-1',
            'filesystems.disks.s3_private.bucket' => 'usayd-academy',
            'filesystems.disks.s3_private.endpoint' => null,
            'filesystems.disks.s3_private.use_path_style_endpoint' => false,
        ]);
    }

    public function test_refuses_nonstaging_and_invalid_prefix_before_network_access(): void
    {
        Storage::shouldReceive('disk')->never();
        $this->artisan('usayd:verify-staging-storage')->assertFailed();
        $this->configureStaging();
        config(['filesystems.disks.s3_private.root' => 'production/']);
        $this->artisan('usayd:verify-staging-storage')->assertFailed();
    }

    public function test_scoped_listing_passes_only_for_explicit_denials(): void
    {
        $this->configureStaging();
        $client = Mockery::mock(S3Client::class);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        Storage::shouldReceive('disk')->with('s3_private')->once()->andReturn($disk);
        $disk->shouldReceive('getClient')->once()->andReturn($client);
        $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => 'staging/', 'MaxKeys' => 1])
            ->once()->andReturn(new Result);
        foreach (['production/', ''] as $prefix) {
            $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => $prefix, 'MaxKeys' => 1])
                ->once()->andThrow(new S3Exception('synthetic deny', new Command('ListObjectsV2'), [
                    'code' => 'AccessDenied',
                    'response' => new Response(403),
                ]));
        }

        $this->artisan('usayd:verify-staging-storage')
            ->expectsOutput('PASS: staging prefix listing permitted.')
            ->expectsOutput('PASS: production and bucket-root listing denied.')
            ->assertSuccessful();
    }

    public function test_fails_when_cross_environment_listing_is_permitted(): void
    {
        $this->configureStaging();
        $client = Mockery::mock(S3Client::class);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        Storage::shouldReceive('disk')->once()->with('s3_private')->andReturn($disk);
        $disk->shouldReceive('getClient')->once()->andReturn($client);
        $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => 'staging/', 'MaxKeys' => 1])
            ->once()->andReturn(new Result);
        $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => 'production/', 'MaxKeys' => 1])
            ->once()->andReturn(new Result);

        $this->artisan('usayd:verify-staging-storage')
            ->expectsOutput('FAIL: unexpected permission to list outside staging.')
            ->assertFailed();
    }

    public function test_explicit_object_roundtrip_uses_only_random_staging_fixture_and_cleans_up(): void
    {
        $this->configureStaging();
        $client = Mockery::mock(S3Client::class);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        Storage::shouldReceive('disk')->with('s3_private')->once()->andReturn($disk);
        $disk->shouldReceive('getClient')->once()->andReturn($client);
        $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => 'staging/', 'MaxKeys' => 1])->once()->andReturn(new Result);
        foreach (['production/', ''] as $prefix) {
            $client->shouldReceive('listObjectsV2')->with(['Bucket' => 'usayd-academy', 'Prefix' => $prefix, 'MaxKeys' => 1])->once()->andThrow(new S3Exception('synthetic deny', new Command('ListObjectsV2'), [
                'code' => 'AccessDenied',
                'response' => new Response(403),
            ]));
        }

        $key = null;
        $client->shouldReceive('putObject')->once()->with(Mockery::on(function (array $args) use (&$key): bool {
            $key = $args['Key'];

            return str_starts_with($key, 'staging/_verification/') && $args['IfNoneMatch'] === '*' && $args['Body'] === 'usayd-staging-verification-v1';
        }))->andReturn(new Result(['VersionId' => 'fixture-version']));
        $client->shouldReceive('getObject')->once()->with(Mockery::on(function (array $args) use (&$key): bool {
            return $key !== null && $args['Key'] === $key && $args['VersionId'] === 'fixture-version';
        }))->andReturn(new Result([
            'Body' => 'usayd-staging-verification-v1',
            'ServerSideEncryption' => 'AES256',
        ]));
        $client->shouldReceive('deleteObject')->once()->with(Mockery::on(function (array $args) use (&$key): bool {
            return $key !== null && $args['Key'] === $key && $args['VersionId'] === 'fixture-version';
        }))->andReturn(new Result);

        $this->artisan('usayd:verify-staging-storage', ['--object-roundtrip' => true])
            ->expectsOutput('PASS: synthetic staging object write, read, encryption and cleanup request.')
            ->assertSuccessful();
    }
}
