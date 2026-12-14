<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\MinioMediaService;
use App\Services\SecurityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SettingsController extends Controller
{
    public const DEFAULTS = [
        // Business & Store Profile
        'store_name' => 'POS Store',
        'store_legal_name' => '',
        'store_phone' => '',
        'store_email' => '',
        'store_address' => '',
        'store_website' => '',
        'tax_id' => '',
        'store_logo_url' => '/logo/edc.svg',
        'timezone' => 'Asia/Phnom_Penh',
        'date_format' => 'DD/MM/YYYY',

        // Currency & Tax
        'default_currency' => 'USD',
        'dual_currency_display' => '1',
        'khr_exchange_rate' => '4100',
        'khr_rounding' => '100',
        'tax_rate' => '0',
        'tax_mode' => 'exclusive',
        'tax_label' => 'VAT',

        // Payment Methods
        'enable_cash' => '1',
        'enable_khqr' => '1',
        'enable_aba_payway' => '1',
        'enable_split_payment' => '1',
        'khqr_merchant_name' => '',
        'khqr_account_id' => '',
        'khqr_qr_image_url' => '',
        'cash_quick_amounts' => '1,5,10,20,50,100',

        // Receipt & Printer
        'receipt_paper_size' => '80mm',
        'receipt_prefix' => 'REC-',
        'receipt_auto_print' => '0',
        'receipt_copies' => '1',
        'receipt_show_logo' => '1',
        'receipt_show_tax_id' => '1',
        'receipt_show_cashier' => '1',
        'receipt_show_customer' => '1',
        'receipt_show_khr' => '1',
        'receipt_show_barcode' => '1',
        'receipt_header' => 'Thank you for shopping!',
        'receipt_footer' => 'Please come again!',

        // POS & Shift Rules
        'require_open_shift' => '0',
        'blind_close_shift' => '0',
        'allow_negative_stock' => '1',
        'pin_required_discount' => '1',
        'pin_required_void' => '0',
        'pin_required_refund' => '0',
        'max_cashier_discount_pct' => '10',
        'cash_variance_alert_threshold' => '5',
        'service_charge_pct' => '0',

        // Tenant Plan & Module Toggles (B2B Franchise / SaaS)
        'tenant_plan' => 'enterprise',
        'module_restaurant' => '1',
        'module_franchise' => '1',
        'module_hrm' => '1',
        'module_integrations' => '1',
        'franchise_royalty_pct' => '5',

        // ERP & E-Commerce Integrations
        'erp_provider' => 'quickbooks',
        'erp_enabled' => '0',
        'ecom_provider' => 'shopify',
        'ecom_store_url' => '',
        'ecom_enabled' => '0',

        // Inventory & PO
        'low_stock_threshold' => '10',
        'expiry_alert_days' => '30',
        'po_prefix' => 'PO-',

        // Loyalty Program
        'loyalty_enabled' => '1',
        'loyalty_earn_rate' => '1',
        'loyalty_redeem_rate' => '0.05',
        'loyalty_min_redeem_points' => '0',
        'loyalty_max_redeem_pct' => '100',

        // Appearance & Localization
        'language' => 'en',
        'background_color' => 'default',

        // Security & Session Governance
        'security_max_login_attempts' => '5',
        'security_lockout_minutes' => '15',
        'security_session_timeout_minutes' => '480',
        'security_idle_lock_minutes' => '0',
        'security_password_min_length' => '6',
        'security_password_require_mixed' => '0',
        'security_single_session_only' => '0',
        'security_ip_allowlist' => '',
        'security_audit_failed_logins' => '1',
    ];

    public static function allSettings(): array
    {
        $rows = DB::table('settings')->pluck('value', 'key')->toArray();
        return array_merge(self::DEFAULTS, $rows);
    }

    public function index()
    {
        return response()->json([
            'status' => 'success',
            'data' => self::allSettings(),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            // Business & Store Profile
            'store_name' => 'nullable|string|max:255',
            'store_legal_name' => 'nullable|string|max:255',
            'store_phone' => 'nullable|string|max:64',
            'store_email' => 'nullable|string|max:255',
            'store_address' => 'nullable|string|max:500',
            'store_website' => 'nullable|string|max:255',
            'tax_id' => 'nullable|string|max:100',
            'store_logo_url' => 'nullable|string|max:500',
            'timezone' => 'nullable|string|max:64',
            'date_format' => 'nullable|in:DD/MM/YYYY,MM/DD/YYYY,YYYY-MM-DD',

            // Currency & Tax
            'default_currency' => 'nullable|in:USD,KHR',
            'dual_currency_display' => 'nullable|in:0,1',
            'khr_exchange_rate' => 'nullable|numeric|min:1',
            'khr_rounding' => 'nullable|in:1,100,500',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'tax_mode' => 'nullable|in:exclusive,inclusive',
            'tax_label' => 'nullable|string|max:32',

            // Payment Methods
            'enable_cash' => 'nullable|in:0,1',
            'enable_khqr' => 'nullable|in:0,1',
            'enable_aba_payway' => 'nullable|in:0,1',
            'enable_split_payment' => 'nullable|in:0,1',
            'khqr_merchant_name' => 'nullable|string|max:255',
            'khqr_account_id' => 'nullable|string|max:255',
            'khqr_qr_image_url' => 'nullable|string|max:500',
            'cash_quick_amounts' => 'nullable|string|max:255',

            // Receipt & Printer
            'receipt_paper_size' => 'nullable|in:80mm,58mm',
            'receipt_prefix' => 'nullable|string|max:20',
            'receipt_auto_print' => 'nullable|in:0,1',
            'receipt_copies' => 'nullable|integer|min:1|max:5',
            'receipt_show_logo' => 'nullable|in:0,1',
            'receipt_show_tax_id' => 'nullable|in:0,1',
            'receipt_show_cashier' => 'nullable|in:0,1',
            'receipt_show_customer' => 'nullable|in:0,1',
            'receipt_show_khr' => 'nullable|in:0,1',
            'receipt_show_barcode' => 'nullable|in:0,1',
            'receipt_header' => 'nullable|string|max:500',
            'receipt_footer' => 'nullable|string|max:500',

            // POS & Shift Rules
            'require_open_shift' => 'nullable|in:0,1',
            'blind_close_shift' => 'nullable|in:0,1',
            'allow_negative_stock' => 'nullable|in:0,1',
            'pin_required_discount' => 'nullable|in:0,1',
            'pin_required_void' => 'nullable|in:0,1',
            'pin_required_refund' => 'nullable|in:0,1',
            'max_cashier_discount_pct' => 'nullable|numeric|min:0|max:100',
            'cash_variance_alert_threshold' => 'nullable|numeric|min:0',
            'service_charge_pct' => 'nullable|numeric|min:0|max:100',

            // Tenant Plan & Module Toggles
            'tenant_plan' => 'nullable|in:starter,pro,enterprise',
            'module_restaurant' => 'nullable|in:0,1',
            'module_franchise' => 'nullable|in:0,1',
            'module_hrm' => 'nullable|in:0,1',
            'module_integrations' => 'nullable|in:0,1',
            'franchise_royalty_pct' => 'nullable|numeric|min:0|max:100',

            // ERP & E-Commerce Integrations
            'erp_provider' => 'nullable|in:quickbooks,xero,sap',
            'erp_enabled' => 'nullable|in:0,1',
            'ecom_provider' => 'nullable|in:shopify,woocommerce',
            'ecom_store_url' => 'nullable|string|max:500',
            'ecom_enabled' => 'nullable|in:0,1',

            // Inventory & PO
            'low_stock_threshold' => 'nullable|integer|min:0|max:100000',
            'expiry_alert_days' => 'nullable|integer|min:1|max:3650',
            'po_prefix' => 'nullable|string|max:20',

            // Loyalty Program
            'loyalty_enabled' => 'nullable|in:0,1',
            'loyalty_earn_rate' => 'nullable|numeric|min:0',
            'loyalty_redeem_rate' => 'nullable|numeric|min:0',
            'loyalty_min_redeem_points' => 'nullable|integer|min:0',
            'loyalty_max_redeem_pct' => 'nullable|numeric|min:0|max:100',

            // Appearance & Localization
            'language' => 'nullable|in:en,km',
            'background_color' => 'nullable|string|max:32',

            // Security & Session Governance
            'security_max_login_attempts' => 'nullable|integer|min:1|max:50',
            'security_lockout_minutes' => 'nullable|integer|min:1|max:1440',
            'security_session_timeout_minutes' => 'nullable|integer|min:0|max:43200',
            'security_idle_lock_minutes' => 'nullable|integer|min:0|max:480',
            'security_password_min_length' => 'nullable|integer|min:6|max:64',
            'security_password_require_mixed' => 'nullable|in:0,1',
            'security_single_session_only' => 'nullable|in:0,1',
            'security_ip_allowlist' => 'nullable|string|max:1000',
            'security_audit_failed_logins' => 'nullable|in:0,1',
        ]);

        if (
            array_key_exists('store_logo_url', $validated) &&
            !MinioMediaService::isAllowedUrl($validated['store_logo_url'], true)
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Store logo must be uploaded to MinIO storage (or use default /logo/edc.svg).',
            ], 422);
        }

        if (
            array_key_exists('khqr_qr_image_url', $validated) &&
            !MinioMediaService::isAllowedUrl($validated['khqr_qr_image_url'])
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'KHQR QR image must be uploaded to MinIO storage.',
            ], 422);
        }

        if (array_key_exists('security_ip_allowlist', $validated)) {
            $rawIps = trim((string) ($validated['security_ip_allowlist'] ?? ''));
            if ($rawIps !== '') {
                $ips = array_values(array_filter(array_map('trim', explode(',', $rawIps))));
                foreach ($ips as $ip) {
                    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                        return response()->json([
                            'status' => 'error',
                            'message' => "Invalid IP address in allowlist: {$ip}",
                        ], 422);
                    }
                }
                $currentIp = (string) $request->ip();
                $isLocalDev = app()->environment('local') && in_array($currentIp, ['127.0.0.1', '::1'], true);
                if (!$isLocalDev && !in_array($currentIp, $ips, true)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "Your current IP ({$currentIp}) must be included in the IP allowlist to prevent locking yourself out.",
                    ], 422);
                }
            }
        }

        $previousSettings = self::allSettings();

        foreach ($validated as $key => $value) {
            $stringValue = $value === null ? '' : (string) $value;
            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                DB::table('settings')->where('key', $key)->update([
                    'value' => $stringValue,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('settings')->insert([
                    'key' => $key,
                    'value' => $stringValue,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (
            array_key_exists('store_logo_url', $validated) &&
            ($previousSettings['store_logo_url'] ?? '') !== (string) ($validated['store_logo_url'] ?? '')
        ) {
            MinioMediaService::deleteByUrlOrKey($previousSettings['store_logo_url'] ?? null);
        }

        if (
            array_key_exists('khqr_qr_image_url', $validated) &&
            ($previousSettings['khqr_qr_image_url'] ?? '') !== (string) ($validated['khqr_qr_image_url'] ?? '')
        ) {
            MinioMediaService::deleteByUrlOrKey($previousSettings['khqr_qr_image_url'] ?? null);
        }

        AuditLogger::log($request, 'settings.updated', 'settings', null, 'System settings updated');

        return response()->json([
            'status' => 'success',
            'message' => 'Settings saved.',
            'data' => self::allSettings(),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => "required|email|max:255|unique:users,email,{$user->id}",
            'avatar_url' => 'sometimes|nullable|string|max:500',
            'new_password' => 'nullable|string|min:6',
        ]);

        if (array_key_exists('avatar_url', $validated) && !MinioMediaService::isAllowedUrl($validated['avatar_url'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profile photo must be uploaded to MinIO storage.',
            ], 422);
        }

        $oldAvatar = $user->avatar_url ?? null;

        $update = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'updated_at' => now(),
        ];

        if (array_key_exists('avatar_url', $validated)) {
            $update['avatar_url'] = $validated['avatar_url'];
        }

        if (!empty($validated['new_password'])) {
            $pwErr = SecurityService::validatePasswordStrength($validated['new_password']);
            if ($pwErr) {
                return response()->json(['status' => 'error', 'message' => $pwErr], 422);
            }
            $update['password'] = Hash::make($validated['new_password']);
        }

        DB::table('users')->where('id', $user->id)->update($update);

        if (
            array_key_exists('avatar_url', $validated) &&
            $oldAvatar &&
            $oldAvatar !== $validated['avatar_url']
        ) {
            MinioMediaService::deleteByUrlOrKey($oldAvatar);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Profile updated successfully.',
            'data' => DB::table('users')
                ->select('id', 'name', 'email', 'avatar_url', 'role', 'outlet_id', 'is_active')
                ->where('id', $user->id)
                ->first(),
        ]);
    }

    public function getTileLayout(Request $request)
    {
        $user = $request->user();
        $row = DB::table('user_terminal_layouts')
            ->where('user_id', $user->id)
            ->first();

        $layout = [];
        if ($row && $row->product_order) {
            $decoded = json_decode($row->product_order, true);
            if (is_array($decoded)) {
                $layout = $decoded;
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'product_ids' => $layout,
            ],
        ]);
    }

    public function saveTileLayout(Request $request)
    {
        $user = $request->user();
        $validated = $request->validate([
            'product_ids' => 'required|array',
            'product_ids.*' => 'integer',
        ]);

        $json = json_encode(array_values($validated['product_ids']));
        $exists = DB::table('user_terminal_layouts')->where('user_id', $user->id)->exists();

        if ($exists) {
            DB::table('user_terminal_layouts')
                ->where('user_id', $user->id)
                ->update([
                    'product_order' => $json,
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('user_terminal_layouts')->insert([
                'user_id' => $user->id,
                'product_order' => $json,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Terminal tile layout saved.',
            'data' => [
                'product_ids' => array_values($validated['product_ids']),
            ],
        ]);
    }
}
