<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\ERP\Enums\ERPTables;
use Laraplate\MES\Enums\MESTables;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = MESTables::LotSequences->value;

        if (Schema::hasTable($table_name)) {
            return;
        }

        Schema::create($table_name, function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->foreignId('company_id')
                ->constrained(ERPTables::Companies->value, 'id', "{$table_name}_company_id_FK")
                ->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'day'], "{$table_name}_company_day_UNIQUE");
        });

        $this->seedFromExistingLots($table_name);
    }

    public function down(): void
    {
        Schema::dropIfExists(MESTables::LotSequences->value);
    }

    /**
     * Seeds each (company, day) counter with the highest number already used that day, so new codes never collide
     * with existing ones. Computed in PHP to stay portable across database drivers. The sequence number of a code
     * is read at the position `{SEQ}` has in the configured format; a code that does not match (a manual one) counts
     * as one lot. Lots without a creation date cannot be placed on a day and are skipped.
     */
    private function seedFromExistingLots(string $sequence_table): void
    {
        $pattern = $this->sequencePattern((string) config('mes.lots.number_format', '{YEAR}{MONTH}{DAY}-{SEQ}'));

        /** @var array<string, array{company_id: int, day: string, last_number: int}> $counters */
        $counters = [];

        DB::table(MESTables::LotNumbers->value)
            ->select(['id', 'company_id', 'code', 'created_at'])
            ->whereNotNull('created_at')
            ->orderBy('id')
            ->chunkById(1000, static function (Collection $lots) use (&$counters, $pattern): void {
                foreach ($lots as $lot) {
                    $day = Carbon::parse((string) $lot->created_at)->toDateString();
                    $key = $lot->company_id . '|' . $day;
                    $counters[$key] ??= ['company_id' => (int) $lot->company_id, 'day' => $day, 'last_number' => 0];
                    $counters[$key]['last_number']++;

                    if ($pattern !== null && preg_match($pattern, (string) $lot->code, $matches) === 1) {
                        $counters[$key]['last_number'] = max($counters[$key]['last_number'], (int) $matches[1]);
                    }
                }
            });

        $now = now();

        foreach (array_chunk(array_values($counters), 500) as $chunk) {
            DB::table($sequence_table)->insert(array_map(
                static fn (array $counter): array => $counter + ['created_at' => $now, 'updated_at' => $now],
                $chunk,
            ));
        }
    }

    /**
     * Regex matching a code built from the format: `{SEQ}` captured, date tokens as digits, literals escaped.
     * Null when the format carries no `{SEQ}`.
     */
    private function sequencePattern(string $format): ?string
    {
        if (! str_contains($format, '{SEQ}')) {
            return null;
        }

        $parts = preg_split('/(\{YEAR\}|\{MONTH\}|\{DAY\}|\{SEQ\})/', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $regex = '';
        $captured = false;

        foreach ($parts === false ? [] : $parts as $part) {
            $regex .= match ($part) {
                '{YEAR}' => '\d{4}',
                '{MONTH}', '{DAY}' => '\d{2}',
                '{SEQ}' => $captured ? '\d+' : '(\d+)',
                default => preg_quote($part, '/'),
            };

            if ($part === '{SEQ}') {
                $captured = true;
            }
        }

        return '/^' . $regex . '$/';
    }
};
