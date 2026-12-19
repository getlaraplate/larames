<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\MES\Enums\MESTables;
use Laraplate\MES\Models\LotSequence;
use Laraplate\MES\Services\LotTracingService;
use Laraplate\MES\Tests\Support\MesTestHelpers;

uses(RefreshDatabase::class);

it('allocates distinct consecutive lot codes from the sequence table', function (): void {
    config()->set('mes.lots.number_format', '{YEAR}{MONTH}{DAY}-{SEQ}');
    $company = MesTestHelpers::makeCompany();
    $day = Carbon::parse('2026-12-10');
    $service = resolve(LotTracingService::class);

    $first = $service->generateLotCode($company->id, $day);
    $second = $service->generateLotCode($company->id, $day);

    $sequence = LotSequence::query()->where('company_id', $company->id)->sole();

    expect($first)->toBe('20261210-0001')
        ->and($second)->toBe('20261210-0002')
        ->and($sequence->last_number)->toBe(2);
});

it('keeps a separate counter per company and per day', function (): void {
    $company = MesTestHelpers::makeCompany();
    $other = MesTestHelpers::makeCompany();
    $service = resolve(LotTracingService::class);

    $service->generateLotCode($company->id, Carbon::parse('2026-12-10'));
    $service->generateLotCode($company->id, Carbon::parse('2026-12-11'));
    $service->generateLotCode($other->id, Carbon::parse('2026-12-10'));

    expect(LotSequence::query()->count())->toBe(3)
        ->and(LotSequence::query()->where('last_number', '!=', 1)->count())->toBe(0);
});

/**
 * Re-creates the sequence table through the migration, so it seeds itself from the lots in the database.
 *
 * @param  list<array{code: string, created_at: string|null}>  $lots
 */
function seedLotSequencesFrom(int $company_id, int $item_id, string $format, array $lots): void
{
    config()->set('mes.lots.number_format', $format);

    foreach ($lots as $lot) {
        DB::table(MESTables::LotNumbers->value)->insert([
            'company_id' => $company_id,
            'item_id' => $item_id,
            'code' => $lot['code'],
            'quantity' => 1,
            'created_at' => $lot['created_at'],
            'updated_at' => $lot['created_at'],
        ]);
    }

    Schema::drop(MESTables::LotSequences->value);

    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_10_000400_create_mes_lot_sequences_table.php';
    $migration->up();
}

it('seeds the counter from a code built with the dash-less format', function (): void {
    $company = MesTestHelpers::makeCompany();
    $item = MesTestHelpers::makeItem($company->id);

    seedLotSequencesFrom($company->id, $item->id, '{YEAR}{MONTH}{DAY}{SEQ}', [
        ['code' => '202612100003', 'created_at' => '2026-12-10 08:00:00'],
    ]);

    expect(LotSequence::query()->where('company_id', $company->id)->sole()->last_number)->toBe(3)
        ->and(resolve(LotTracingService::class)->generateLotCode($company->id, Carbon::parse('2026-12-10')))->toBe('202612100004');
});

it('seeds the counter when the sequence is not the last token of the format', function (): void {
    $company = MesTestHelpers::makeCompany();
    $item = MesTestHelpers::makeItem($company->id);

    seedLotSequencesFrom($company->id, $item->id, 'LOT-{SEQ}/{YEAR}', [
        ['code' => 'LOT-0007/2026', 'created_at' => '2026-12-10 08:00:00'],
    ]);

    expect(LotSequence::query()->where('company_id', $company->id)->sole()->last_number)->toBe(7);
});

it('counts a manual code as one lot and skips lots without a creation date', function (): void {
    $company = MesTestHelpers::makeCompany();
    $item = MesTestHelpers::makeItem($company->id);

    seedLotSequencesFrom($company->id, $item->id, '{YEAR}{MONTH}{DAY}-{SEQ}', [
        ['code' => 'MANUAL-2026', 'created_at' => '2026-12-10 08:00:00'],
        ['code' => '20261210-0099', 'created_at' => null],
    ]);

    $sequence = LotSequence::query()->where('company_id', $company->id)->sole();

    expect($sequence->last_number)->toBe(1)
        ->and(Carbon::parse((string) $sequence->day)->toDateString())->toBe('2026-12-10');
});

/**
 * The selects the service runs on the sequence table while it allocates one code.
 *
 * @return list<string>
 */
function lotSequenceSelects(Closure $allocation): array
{
    $selects = [];

    DB::listen(static function (QueryExecuted $query) use (&$selects): void {
        if (str_starts_with(mb_strtolower($query->sql), 'select') && str_contains($query->sql, MESTables::LotSequences->value)) {
            $selects[] = $query->sql;
        }
    });

    $allocation();

    return $selects;
}

it('locks an existing sequence row by its primary key, never by a lookup that may match nothing', function (): void {
    $company = MesTestHelpers::makeCompany();
    $day = Carbon::parse('2026-12-10');
    $service = resolve(LotTracingService::class);
    $service->generateLotCode($company->id, $day);

    $selects = lotSequenceSelects(static fn (): string => $service->generateLotCode($company->id, $day));

    expect($selects)->toHaveCount(2)
        ->and($selects[0])->toContain('company_id')
        ->and($selects[1])->toContain('"id" = ?')
        ->and($selects[1])->not->toContain('company_id');
});

it('absorbs a lost creation race on the first lot of the day and still counts from one', function (): void {
    $company = MesTestHelpers::makeCompany();
    $day = Carbon::parse('2026-12-10');
    $raced = false;

    DB::listen(static function (QueryExecuted $query) use (&$raced, $company, $day): void {
        if ($raced || ! str_starts_with(mb_strtolower($query->sql), 'select') || ! str_contains($query->sql, MESTables::LotSequences->value)) {
            return;
        }

        // Another request creates the row right after this lookup found nothing.
        $raced = true;
        DB::table(MESTables::LotSequences->value)->insert([
            'company_id' => $company->id,
            'day' => $day->toDateString(),
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $code = resolve(LotTracingService::class)->generateLotCode($company->id, $day);

    expect($raced)->toBeTrue()
        ->and(LotSequence::query()->where('company_id', $company->id)->sole()->last_number)->toBe(1)
        ->and($code)->toEndWith('0001');
});
