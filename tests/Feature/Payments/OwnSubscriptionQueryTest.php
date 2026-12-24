<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Modules\Payments\Application\DTOs\SubscriptionRead;
use App\Modules\Payments\Application\Ports\SubscriptionReader;
use App\Modules\Payments\Application\Queries\ListOwnSubscriptions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;
use UnexpectedValueException;

/** Test-only query adapter. The temporary table is not a production schema. */
final class OwnSubscriptionQueryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('mysql', DB::connection()->getDriverName());
        DB::statement('CREATE TEMPORARY TABLE usayd_test_subscription_read (id VARCHAR(64) PRIMARY KEY, learner_id BIGINT NOT NULL, package_id VARCHAR(64) NOT NULL, status VARCHAR(64) NOT NULL, credits_remaining INT NOT NULL) ENGINE=InnoDB');
        DB::table('usayd_test_subscription_read')->insert([
            ['id' => 'sub-a', 'learner_id' => 7, 'package_id' => 'pkg-a', 'status' => 'fixture-active', 'credits_remaining' => 4],
            ['id' => 'sub-b', 'learner_id' => 8, 'package_id' => 'pkg-b', 'status' => 'fixture-active', 'credits_remaining' => 9],
            ['id' => 'sub-c', 'learner_id' => 7, 'package_id' => 'pkg-c', 'status' => 'fixture-active', 'credits_remaining' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS usayd_test_subscription_read');
        } finally {
            parent::tearDown();
        }
    }

    public function test_query_returns_only_own_rows_and_respects_page_limit(): void
    {
        $query = new ListOwnSubscriptions($this->reader());
        $rows = $query->execute(7, 'learner', 2);

        self::assertSame(['sub-a', 'sub-c'], array_map(fn (SubscriptionRead $row): string => $row->id, $rows));
        self::assertSame([4, 0], array_map(fn (SubscriptionRead $row): int => $row->creditsRemaining, $rows));
        self::assertSame('sub-b', $query->execute(8, 'learner', 1)[0]->id);
        self::assertCount(1, $query->execute(7, 'learner', 1));
        self::assertSame([], $query->execute(9, 'learner', 2));
    }

    public function test_malformed_unscoped_database_reader_is_rejected(): void
    {
        $query = new ListOwnSubscriptions($this->reader(false));
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('subscription_reader_scope_violation');

        $query->execute(7, 'learner', 3);
    }

    public function test_whitespace_only_projection_identifier_is_rejected(): void
    {
        DB::table('usayd_test_subscription_read')->insert([
            'id' => ' ', 'learner_id' => 9, 'package_id' => 'pkg-a', 'status' => 'fixture-active', 'credits_remaining' => 0,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_subscription_projection');

        (new ListOwnSubscriptions($this->reader()))->execute(9, 'learner', 1);
    }

    private function reader(bool $scoped = true): SubscriptionReader
    {
        return new class($scoped) implements SubscriptionReader
        {
            public function __construct(private readonly bool $scoped) {}

            public function forLearner(int $learnerAccountId, int $limit): array
            {
                $query = DB::table('usayd_test_subscription_read');

                if ($this->scoped) {
                    $query->where('learner_id', $learnerAccountId);
                }

                return $query->orderBy('id')->limit($limit)->get()->map(
                    fn (object $row): SubscriptionRead => new SubscriptionRead(
                        $row->id,
                        (int) $row->learner_id,
                        $row->package_id,
                        $row->status,
                        (int) $row->credits_remaining,
                    )
                )->all();
            }
        };
    }
}
