<?php

declare(strict_types=1);

namespace App\Services\Coupons;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Local coupons stored independently of the Connectix seller API.
 *
 * Mirrors v8 `services/LocalCouponService.php`: local_coupons owns the coupon
 * definition, while coupon_restrictions owns its optional successful-payment
 * usage cap. Redemption counts are always derived from settled payments.
 */
class LocalCouponService
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $rows = DB::table('local_coupons')->orderByDesc('id')->get();

        return $rows->map(fn (object $row): array => $this->toAdminShape($row))->all();
    }

    public function find(string $code): ?array
    {
        $row = DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->first();

        return $row === null ? null : $this->toAdminShape($row);
    }

    /** @param array<string, mixed> $fields */
    public function add(array $fields): void
    {
        $data = $this->validateAndMap($fields);

        try {
            if (DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower($data['code'])])->exists()) {
                throw ValidationException::withMessages(['code' => 'این کد قبلاً ساخته شده است.']);
            }
            DB::table('local_coupons')->insert($data);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw ValidationException::withMessages(['code' => 'این کد قبلاً ساخته شده است.']);
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $fields */
    public function update(string $code, array $fields): void
    {
        $old = DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->first();
        if ($old === null) {
            throw ValidationException::withMessages(['code' => 'کد پیدا نشد.']);
        }

        $data = $this->validateAndMap($fields);
        try {
            if (DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower($data['code'])])->where('id', '<>', $old->id)->exists()) {
                throw ValidationException::withMessages(['code' => 'این کد قبلاً ساخته شده است.']);
            }
            DB::table('local_coupons')->where('id', $old->id)->update($data);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw ValidationException::withMessages(['code' => 'این کد قبلاً ساخته شده است.']);
            }

            throw $exception;
        }
    }

    public function delete(string $code): void
    {
        DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->delete();
    }

    public function setActive(string $code, bool $active): void
    {
        DB::table('local_coupons')->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])->update(['is_active' => $active]);
    }

    /** @return list<array<string, mixed>> */
    public function asRemoteShape(): array
    {
        return array_map(function (array $coupon): array {
            $planIds = $coupon['plan_ids'];

            return [
                'id' => 'local_'.$coupon['id'],
                'code' => $coupon['code'],
                'coupon_code' => $coupon['code'],
                'is_active' => (bool) $coupon['is_active'],
                'per_cent' => $coupon['kind'] === 'percent' ? (int) $coupon['value'] : null,
                'amount' => $coupon['kind'] === 'fixed' ? (int) $coupon['value'] : null,
                'start_date_text' => $this->dateToText($coupon['starts_at']),
                'end_date_text' => $this->dateToText($coupon['ends_at']),
                'is_applied_to_all_plans' => ! is_array($planIds),
                'plans_ids' => is_array($planIds) ? $planIds : [],
                'is_local' => true,
            ];
        }, $this->all());
    }

    /** @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function validateAndMap(array $fields): array
    {
        $code = trim((string) ($fields['code'] ?? ''));
        if (! preg_match('/^[A-Za-z0-9_\-]{3,40}$/', $code)) {
            throw ValidationException::withMessages(['code' => 'کد باید ۳ تا ۴۰ کاراکتر و فقط شامل حروف انگلیسی، عدد، _ و - باشد.']);
        }

        $kind = ($fields['kind'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $value = (int) preg_replace('/\D+/', '', (string) ($fields['value'] ?? '0'));
        if (($kind === 'percent' && ($value < 1 || $value > 100)) || ($kind === 'fixed' && ($value < 1 || $value > 1_000_000_000))) {
            throw ValidationException::withMessages(['value' => $kind === 'percent' ? 'درصد تخفیف باید بین ۱ تا ۱۰۰ باشد.' : 'مبلغ تخفیف نامعتبر است.']);
        }

        $startsAt = $this->normalizeDate($fields['starts_at'] ?? null);
        $endsAt = $this->normalizeDate($fields['ends_at'] ?? null);
        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            throw ValidationException::withMessages(['ends_at' => 'پایان باید بعد از شروع باشد.']);
        }

        $planIds = null;
        if (is_array($fields['plan_ids'] ?? null) && $fields['plan_ids'] !== []) {
            $planIds = array_values(array_unique(array_filter(array_map('strval', $fields['plan_ids']), static fn (string $id): bool => preg_match('/^L[1-9][0-9]*$/', $id) === 1)));
        }

        return [
            'code' => $code,
            'per_cent' => $kind === 'percent' ? $value : null,
            'amount' => $kind === 'fixed' ? $value : null,
            'is_active' => (bool) ($fields['is_active'] ?? false),
            'start_at' => $startsAt,
            'end_at' => $endsAt,
            'plan_ids' => $planIds === null ? null : json_encode($planIds, JSON_UNESCAPED_UNICODE),
            'note' => mb_substr(trim((string) ($fields['note'] ?? '')), 0, 255),
        ];
    }

    /** @return array<string, mixed> */
    private function toAdminShape(object $row): array
    {
        $planIds = $row->plan_ids !== null && $row->plan_ids !== '' ? json_decode((string) $row->plan_ids, true) : null;
        $code = (string) $row->code;

        return [
            'id' => (int) $row->id,
            'code' => $code,
            'kind' => $row->per_cent !== null ? 'percent' : 'fixed',
            'value' => (int) ($row->per_cent ?? $row->amount ?? 0),
            'max_uses' => ($limit = DB::table('coupon_restrictions')->where('coupon_code', $code)->value('usage_limit')) === null ? null : (int) $limit,
            'used_count' => (int) DB::table('payments')->where('coupon', $code)->whereIn('is_paid', ['1', 'APPROVED'])->count(),
            'starts_at' => $row->start_at,
            'ends_at' => $row->end_at,
            'plan_ids' => is_array($planIds) ? $planIds : null,
            'note' => (string) ($row->note ?? ''),
            'is_active' => (bool) $row->is_active,
        ];
    }

    private function normalizeDate(mixed $value): ?string
    {
        $value = trim(str_replace('T', ' ', (string) ($value ?? '')));
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'Asia/Tehran')->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            throw ValidationException::withMessages(['starts_at' => 'فرمت تاریخ نامعتبر است.']);
        }
    }

    private function dateToText(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value, 'Asia/Tehran')->format('Y-m-d\\TH:i:s.000\\Z');
    }
}
