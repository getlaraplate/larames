<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
