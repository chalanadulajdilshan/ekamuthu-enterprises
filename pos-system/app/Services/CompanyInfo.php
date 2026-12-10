<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Company details for the public website. The ERP's active company profile (main Ekamuthu
 * database, read-only) is used first: name, logo, favicon, address, phones, email.
 * Anything missing there, or the whole profile when the main database cannot be reached,
 * falls back to the POS Settings.
 */
class CompanyInfo
{
    /** Sri Lankan numbers in the usual local style: 94112710266 / +94 11 271 0266 -> 011 271 0266. */
    public static function formatPhone(string $raw): string
    {
        $d = preg_replace('/\D/', '', $raw);
        if (strlen($d) === 11 && str_starts_with($d, '94')) {
            $d = '0'.substr($d, 2);
        }

        return strlen($d) === 10 && $d[0] === '0'
            ? substr($d, 0, 3).' '.substr($d, 3, 3).' '.substr($d, 6)
            : $raw; // anything else is shown exactly as entered
    }

    public static function get(): object
    {
        static $info;
        if ($info) {
            return $info;
        }

        $erp = RentCatalog::enabled() ? Cache::remember('shop.company_profile', 600, function () {
            try {
                return DB::connection('rent')->table('company_profile')->where('is_active', 1)->orderBy('id')->first() ?: false;
            } catch (Throwable) {
                return false;
            }
        }) : false;

        $s = Setting::allValues();
        $clean = fn ($v) => trim((string) $v);
        $erpPhones = $erp ? array_values(array_filter(array_map($clean, [$erp->mobile_number_1 ?? '', $erp->mobile_number_2 ?? '', $erp->mobile_number_3 ?? '']))) : [];
        $phones = array_map([self::class, 'formatPhone'], $erpPhones ?: array_values(array_filter([$clean($s['store_phone'])])));
        $logos = main_site_url().'/uploads/company-logos/';

        return $info = (object) [
            'name' => $clean($erp->name ?? '') ?: $s['store_name'],
            'address' => $clean($erp->address ?? '') ?: $clean($s['store_address']),
            'phones' => $phones,
            'phone' => $phones[0] ?? '',
            'email' => $clean($erp->email ?? '') ?: $clean($s['site_email']),
            'reg_no' => $clean($erp->registration_number ?? ''),
            'logo_url' => ! empty($erp->image_name) ? $logos.rawurlencode($erp->image_name) : null,
            'favicon_url' => ! empty($erp->favicon) ? $logos.rawurlencode($erp->favicon) : null,
            'from_erp' => (bool) $erp,
        ];
    }
}
