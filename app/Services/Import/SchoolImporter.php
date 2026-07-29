<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\District;
use App\Models\School;
use App\Models\SubDistrict;
use App\Support\Import\ImportResult;
use App\Support\Import\SpreadsheetReader;
use App\Support\Sanitizer;
use Illuminate\Support\Facades\DB;

/**
 * Loads the school master list from a spreadsheet.
 *
 * Expected columns (header names, any case, spaces or underscores):
 *
 *   code           required, the official school code - also the update key
 *   name_en        required
 *   name_ml        optional
 *   district       required - district name or code
 *   sub_district   optional - sub-district name or code within that district
 *   place, post_office, pincode, address, category, management, medium, phone, email
 *
 * Re-running the same file updates rather than duplicates, so a corrected sheet can
 * simply be imported again.
 */
final class SchoolImporter
{
    /**
     * Cached lookups - a 10,000-row sheet must not do 10,000 district queries.
     *
     * @var array<string, District>
     */
    private array $districts = [];

    /** @var array<string, SubDistrict> */
    private array $subDistricts = [];

    public function __construct(private readonly SpreadsheetReader $reader) {}

    public function import(string $path): ImportResult
    {
        $result = new ImportResult;
        $rows = $this->reader->read($path);

        $this->cacheGeography();

        foreach ($rows as ['row' => $number, 'data' => $data]) {
            try {
                $this->importRow($data, $result);
            } catch (\Throwable $e) {
                $result->fail($number, $e->getMessage());
            }
        }

        return $result;
    }

    /** @param array<string, string|null> $data */
    private function importRow(array $data, ImportResult $result): void
    {
        $code = Sanitizer::text($data['code'] ?? null);
        $nameEn = Sanitizer::text($data['name_en'] ?? $data['name'] ?? null);

        if ($code === null) {
            throw new \RuntimeException('Missing school code.');
        }

        if ($nameEn === null) {
            throw new \RuntimeException('Missing school name.');
        }

        $districtKey = $this->key($data['district'] ?? null);
        $district = $districtKey === null ? null : ($this->districts[$districtKey] ?? null);

        if ($districtKey !== null && $district === null) {
            throw new \RuntimeException("Unknown district: {$data['district']}");
        }

        $subDistrict = $this->resolveSubDistrict($data, $district);

        // District and state are taken from the sub-district where there is one, so
        // the denormalised columns can never disagree with the geography chain.
        $districtId = $subDistrict === null ? $district?->id : $subDistrict->district_id;
        $stateId = $subDistrict === null ? $district?->state_id : $subDistrict->district?->state_id;

        $attributes = [
            'name_en' => $nameEn,
            'name_ml' => Sanitizer::text($data['name_ml'] ?? null),
            'sub_district_id' => $subDistrict?->id,
            'district_id' => $districtId,
            'state_id' => $stateId,
            'address_line' => Sanitizer::text($data['address'] ?? $data['address_line'] ?? null),
            'place' => Sanitizer::text($data['place'] ?? null),
            'post_office' => Sanitizer::text($data['post_office'] ?? null),
            'pincode' => Sanitizer::digits($data['pincode'] ?? null),
            'category' => $this->enum($data['category'] ?? null, ['LP', 'UP', 'HS', 'HSS']),
            'management' => $this->enum(
                $data['management'] ?? null,
                ['govt', 'aided', 'unaided', 'cbse', 'others'],
                lower: true,
            ),
            'medium' => Sanitizer::text($data['medium'] ?? null),
            'phone' => Sanitizer::phone($data['phone'] ?? null),
            'email' => Sanitizer::email($data['email'] ?? null),
            'is_active' => true,
        ];

        DB::transaction(function () use ($code, $attributes, $result): void {
            $school = School::query()->firstOrNew(['code' => $code]);
            $existed = $school->exists;

            $school->fill($attributes)->save();

            $existed ? $result->updated++ : $result->created++;
        });
    }

    /** @param array<string, string|null> $data */
    private function resolveSubDistrict(array $data, ?District $district): ?SubDistrict
    {
        $key = $this->key($data['sub_district'] ?? $data['subdistrict'] ?? null);

        if ($key === null) {
            return null;
        }

        // Scoped to the district first: sub-district names repeat across Kerala.
        if ($district !== null && isset($this->subDistricts["{$district->id}|{$key}"])) {
            return $this->subDistricts["{$district->id}|{$key}"];
        }

        $match = $this->subDistricts[$key] ?? null;

        if ($match === null) {
            throw new \RuntimeException("Unknown sub district: {$data['sub_district']}");
        }

        return $match;
    }

    private function cacheGeography(): void
    {
        foreach (District::query()->get() as $district) {
            $this->districts[$this->key($district->code)] = $district;
            $this->districts[$this->key($district->name_en)] = $district;

            if ($district->name_ml !== null) {
                $this->districts[$this->key($district->name_ml)] = $district;
            }
        }

        foreach (SubDistrict::query()->with('district')->get() as $sub) {
            foreach ([$sub->code, $sub->name_en, $sub->name_ml] as $value) {
                $key = $this->key($value);

                if ($key === null) {
                    continue;
                }

                $this->subDistricts[$key] ??= $sub;
                $this->subDistricts["{$sub->district_id}|{$key}"] = $sub;
            }
        }
    }

    /** Lookup key: case and punctuation in a hand-typed sheet must not matter. */
    private function key(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return str($value)->lower()->replaceMatches('/[^a-z0-9]/', '')->value();
    }

    /** @param list<string> $allowed */
    private function enum(?string $value, array $allowed, bool $lower = false): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalised = $lower ? mb_strtolower(trim($value)) : mb_strtoupper(trim($value));

        return in_array($normalised, $allowed, true) ? $normalised : null;
    }
}
