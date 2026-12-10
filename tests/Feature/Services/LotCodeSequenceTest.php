<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\MES\Enums\MESTables;
use Modules\MES\Models\LotSequence;
use Modules\MES\Services\LotTracingService;
use Modules\MES\Tests\Support\MesTestHelpers;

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
