<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Association;
use App\Models\City;
use App\Models\District;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Setting;
use App\Services\AssociationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AssociationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Association::with(['manager', 'city', 'district']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('name_en', 'like', "%{$search}%")
                  ->orWhere('registration_number', 'like', "%{$search}%")
                  ->orWhere('association_number', 'like', "%{$search}%")
                  ->orWhere('unified_number', 'like', "%{$search}%");
            });
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $perPage = (int) $request->query('per_page', 15);
        $records = $query->latest('id')->paginate($perPage);

        return response()->json([
            'data' => $records->items(),
            'meta' => [
                'current_page' => $records->currentPage(),
                'last_page'    => $records->lastPage(),
                'per_page'     => $records->perPage(),
                'total'        => $records->total(),
            ],
        ]);
    }

    public function stats(): JsonResponse
    {
        return response()->json([
            'total'    => Association::count(),
            'active'   => Association::where('status', 'active')->count(),
            'inactive' => Association::where('status', 'inactive')->count(),
            'draft'    => Association::where('status', 'draft')->count(),
        ]);
    }

    private function castBooleans(Request $request): void
    {
        foreach (['has_commission', 'has_national_address'] as $field) {
            if ($request->has($field)) {
                $request->merge([
                    $field => filter_var($request->input($field), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
                ]);
            }
        }
    }

    private function nationalAddressRequired(Request $request, ?Association $association = null): bool
    {
        $status = $request->input('status', $association?->status ?? 'active');

        return $status !== 'draft';
    }

    /**
     * Keep the national-address names and their relational IDs in sync before
     * validation. Older clients sent only the text fields, while newer clients
     * use the city/district selectors as the canonical source.
     */
    private function normalizeLocationInput(Request $request, ?Association $association = null): void
    {
        $cityId = $request->input('city_id', $association?->city_id);
        $districtId = $request->input('district_id', $association?->district_id);
        $cityName = trim((string) $request->input('address_city_name', $association?->address_city_name));
        $districtName = trim((string) $request->input('address_district', $association?->address_district));
        $addressType = $request->input('address_type', $association?->address_type ?? 'full');

        $city = $cityId ? City::find($cityId) : null;
        if (!$city && $cityName !== '') {
            $city = City::query()
                ->where('name_ar', $cityName)
                ->orWhere('name_en', $cityName)
                ->first();
        }

        $district = $districtId ? District::find($districtId) : null;
        if (!$district && $districtName !== '') {
            $district = District::query()
                ->when($city, fn ($query) => $query->where('city_id', $city->id))
                ->where(function ($query) use ($districtName) {
                    $query->where('name_ar', $districtName)
                        ->orWhere('name_en', $districtName);
                })
                ->first();
        }

        $normalized = [];
        if ($city) {
            $normalized['city_id'] = $city->id;
            if ($addressType === 'full') {
                $normalized['address_city_name'] = $city->name_ar ?: $city->name_en;
            }
        }
        if ($district) {
            $normalized['district_id'] = $district->id;
            if ($addressType === 'full') {
                $normalized['address_district'] = $district->name_ar ?: $district->name_en;
            }
        }
        if ($request->has('email')) {
            $email = trim((string) $request->input('email'));
            $normalized['email'] = $email === '' ? null : $email;
        }
        if ($request->has('phone')) {
            $phone = trim((string) $request->input('phone'));
            $normalized['phone'] = $phone === '' ? null : $phone;
        }

        if ($normalized) {
            $request->merge($normalized);
        }
    }

    /**
     * Persist one canonical representation for relational location, national
     * address, and the legacy city/address columns still used by older clients.
     */
    private function canonicalizeLocationData(array $data, ?Association $association = null): array
    {
        $existing = $association?->only([
            'has_national_address', 'address_type', 'address_short_code',
            'address_region', 'address_city_name', 'address_district',
            'address_street', 'address_building_no', 'address_additional_no',
            'address_postal_code', 'address_unit_no', 'city_id', 'district_id',
        ]) ?? [];
        $effective = array_merge($existing, $data);

        $city = !empty($effective['city_id']) ? City::find($effective['city_id']) : null;
        $district = !empty($effective['district_id']) ? District::find($effective['district_id']) : null;

        if ($city) {
            $data['city_id'] = $city->id;
            $data['city'] = $city->name_ar ?: $city->name_en;
        }

        $hasNationalAddress = (bool) ($effective['has_national_address'] ?? false);
        if (!$hasNationalAddress) {
            foreach ([
                'address_short_code', 'address_region', 'address_city_name',
                'address_district', 'address_street', 'address_building_no',
                'address_additional_no', 'address_postal_code', 'address_unit_no',
            ] as $field) {
                $data[$field] = null;
            }
            $data['address_type'] = 'full';
            $data['address'] = null;

            return $data;
        }

        $addressType = ($effective['address_type'] ?? 'full') === 'short' ? 'short' : 'full';
        $data['address_type'] = $addressType;

        if ($addressType === 'short') {
            foreach ([
                'address_region', 'address_city_name', 'address_district',
                'address_street', 'address_building_no', 'address_additional_no',
                'address_postal_code', 'address_unit_no',
            ] as $field) {
                $data[$field] = null;
            }
            $data['address'] = $effective['address_short_code'] ?: null;

            return $data;
        }

        $data['address_short_code'] = null;
        if ($city) {
            $data['address_city_name'] = $city->name_ar ?: $city->name_en;
        }
        if ($district) {
            $data['district_id'] = $district->id;
            $data['address_district'] = $district->name_ar ?: $district->name_en;
        }

        $effective = array_merge($effective, $data);
        $parts = array_filter([
            $effective['address_region'] ?? null,
            $effective['address_city_name'] ?? null,
            $effective['address_district'] ?? null,
            $effective['address_street'] ?? null,
            $effective['address_building_no'] ?? null,
            $effective['address_additional_no'] ?? null,
            $effective['address_postal_code'] ?? null,
            $effective['address_unit_no'] ?? null,
        ], fn ($part) => $part !== null && $part !== '');
        $data['address'] = $parts ? implode('، ', $parts) : null;

        return $data;
    }

    private function normalizeIbanInput(Request $request): void
    {
        $iban = $request->input('iban');
        if (app(AssociationContext::class)->isEndowments() && is_string($iban)) {
            $iban = preg_replace('/\s+/u', '', $iban) ?? $iban;
            $request->merge(['iban' => $iban === '' ? null : strtoupper($iban)]);
        }
    }

    private function detailData(Association $association): array
    {
        $data = $association->toArray();

        if (app(AssociationContext::class)->isEndowments()) {
            $data += $association->only(['bank_name', 'iban']);
        }

        return $data;
    }

    private function validationRules(Request $request, bool $isUpdate = false, ?Association $association = null): array
    {
        $nationalAddressRequired = $this->nationalAddressRequired($request, $association);
        $addressType = $request->input('address_type', $association?->address_type ?? 'full');
        $hasNationalAddressRules = $nationalAddressRequired
            ? ['required', 'accepted']
            : ['nullable', 'boolean'];
        $fullAddressRequired = $nationalAddressRequired && $addressType !== 'short';
        $shortAddressRequired = $nationalAddressRequired && $addressType === 'short';
        $locationRequired = $nationalAddressRequired ? 'required' : 'nullable';
        $cityId = $request->input('city_id', $association?->city_id);

        return [
            'name'                => [$isUpdate ? 'sometimes' : ($request->input('status') === 'draft' ? 'nullable' : 'required'), 'string', 'max:255'],
            'name_en'             => ['nullable', 'string', 'max:255'],
            'logo'                => ['nullable', 'image', 'max:2048'],
            'registration_number' => ['nullable', 'string', 'max:255', Rule::unique('associations', 'registration_number')->ignore($association?->id)],
            'association_number'  => ['nullable', 'string', 'max:255'],
            'established_date'    => ['nullable', 'date'],
            'first_approval_date' => ['nullable', 'date'],
            'expiry_date'         => ['nullable', 'date'],
            'unified_number'      => ['nullable', 'string', 'max:255'],
            'establishment_number'=> ['nullable', 'string', 'max:255'],
            'status'              => ['nullable', 'string', 'in:active,inactive,draft'],
            'management_model'    => ['nullable', 'string', 'max:255'],
            'phone'               => ['nullable', 'string', 'max:50'],
            'email'               => ['nullable', 'email', 'max:255'],
            ...(app(AssociationContext::class)->isEndowments() ? [
                'bank_name' => ['nullable', 'string', 'max:255'],
                'iban' => ['nullable', 'string', 'regex:/\A[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}\z/'],
            ] : []),
            'latitude'            => ['nullable', 'numeric'],
            'longitude'           => ['nullable', 'numeric'],
            'city_id'             => [$locationRequired, 'integer', 'exists:cities,id'],
            'district_id'         => [
                $locationRequired,
                'integer',
                Rule::exists('districts', 'id')->where(fn ($query) => $query->where('city_id', $cityId)),
            ],
            'manager_id'          => ['nullable', 'integer', 'exists:association_managers,id'],
            'manager_start_date'  => ['nullable', 'date'],
            'manager_end_date'    => ['nullable', 'date'],
            'manager_salary'      => ['nullable', 'numeric', 'min:0'],
            'has_commission'      => ['nullable', 'boolean'],
            'commission_type'     => ['nullable', 'string', 'in:fixed,percentage'],
            'commission_value'    => ['nullable', 'numeric', 'min:0'],
            'has_national_address' => $hasNationalAddressRules,
            'address_type'        => [$nationalAddressRequired ? 'required' : 'nullable', 'string', 'in:full,short'],
            'address_short_code'  => [$shortAddressRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'address_region'      => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'address_city_name'   => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'address_district'    => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'address_street'      => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:255'],
            'address_building_no' => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:50'],
            'address_additional_no' => ['nullable', 'string', 'max:50'],
            'address_postal_code' => [$fullAddressRequired ? 'required' : 'nullable', 'string', 'max:10'],
            'address_unit_no'     => ['nullable', 'string', 'max:50'],
        ];
    }

    private static function arMessages(): array
    {
        $endowment = app(AssociationContext::class)->isEndowments();
        $name = $endowment ? 'اسم الوقف' : 'اسم الجمعية';
        $workspace = $endowment ? 'الوقف' : 'الجمعية';

        return [
            'name.required'          => $name.' مطلوب',
            'name.string'            => $name.' يجب أن يكون نصاً',
            'name.max'               => $name.' يجب ألا يتجاوز 255 حرفاً',
            'registration_number.unique' => $endowment ? 'رقم صك الوقف مستخدم مسبقاً' : 'رقم تسجيل الجمعية مستخدم مسبقاً',
            'logo.image'             => 'الشعار يجب أن يكون صورة',
            'logo.max'               => 'حجم الشعار يجب ألا يتجاوز 2 ميجابايت',
            'status.in'              => 'الحالة غير صالحة',
            'phone.max'              => 'رقم الجوال يجب ألا يتجاوز 50 حرفاً',
            'email.email'            => 'صيغة البريد الإلكتروني غير صحيحة',
            'email.max'              => 'البريد الإلكتروني يجب ألا يتجاوز 255 حرفاً',
            'bank_name.string'       => 'اسم البنك يجب أن يكون نصاً',
            'bank_name.max'          => 'اسم البنك يجب ألا يتجاوز 255 حرفاً',
            'iban.string'            => 'الآيبان يجب أن يكون نصاً',
            'iban.regex'             => 'صيغة الآيبان غير صحيحة',
            'city_id.required'       => 'المدينة مطلوبة ضمن العنوان الوطني',
            'city_id.exists'         => 'المدينة المحددة غير موجودة',
            'district_id.required'   => 'الحي مطلوب ضمن العنوان الوطني',
            'district_id.exists'     => 'الحي المحدد لا يتبع المدينة المختارة أو غير موجود',
            'manager_id.exists'      => $endowment ? 'الناظر المحدد غير موجود' : 'الرئيس المحدد غير موجود',
            'manager_salary.numeric' => 'الأجر يجب أن يكون رقماً',
            'manager_salary.min'     => 'الأجر يجب أن يكون أكبر من أو يساوي صفر',
            'commission_value.numeric' => 'قيمة العمولة يجب أن تكون رقماً',
            'commission_value.min'   => 'قيمة العمولة يجب أن تكون أكبر من أو يساوي صفر',
            'latitude.numeric'       => 'خط العرض يجب أن يكون رقماً',
            'longitude.numeric'      => 'خط الطول يجب أن يكون رقماً',
            'has_national_address.required' => 'العنوان الوطني إلزامي عند إنشاء أو تفعيل '.$workspace,
            'has_national_address.accepted' => 'العنوان الوطني إلزامي عند إنشاء أو تفعيل '.$workspace,
            'address_type.required'   => 'نوع العنوان الوطني مطلوب',
            'address_short_code.required' => 'رمز العنوان المختصر مطلوب',
            'address_region.required' => 'المنطقة مطلوبة في العنوان الوطني',
            'address_city_name.required' => 'المدينة مطلوبة في العنوان الوطني',
            'address_district.required' => 'الحي مطلوب في العنوان الوطني',
            'address_street.required' => 'الشارع مطلوب في العنوان الوطني',
            'address_building_no.required' => 'رقم المبنى مطلوب في العنوان الوطني',
            'address_postal_code.required' => 'الرمز البريدي مطلوب في العنوان الوطني',
        ];
    }

    private function handleLogo(Request $request, ?Association $existing = null): ?string
    {
        if ($request->hasFile('logo')) {
            return $request->file('logo')->store('associations/logos', 'public');
        }
        return null;
    }

    public function store(Request $request): JsonResponse
    {
        $this->castBooleans($request);
        $this->normalizeLocationInput($request);
        $this->normalizeIbanInput($request);
        $data = $request->validate($this->validationRules($request), self::arMessages());
        $data = $this->canonicalizeLocationData($data);

        $logoPath = $this->handleLogo($request);
        if ($logoPath) {
            $data['logo'] = $logoPath;
        } else {
            unset($data['logo']);
        }

        $association = Association::create($data);
        $context = app(AssociationContext::class);
        $endowment = $context->isEndowments();
        $selected = $context->id;
        $context->id = $association->id;
        try {
            ActivityLog::record('association', $association->id, 'created', $endowment ? 'تم إنشاء وقف جديد' : 'تم إنشاء جمعية جديدة');
        } finally {
            $context->id = $selected;
        }

        return response()->json([
            'message' => $endowment ? 'تم إنشاء الوقف بنجاح' : 'تم إنشاء الجمعية بنجاح',
            'data'    => $this->detailData($association->load(['manager', 'city', 'district'])),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $association = Association::with([
            'properties.units', 'manager', 'city', 'district',
            'facilities', 'bookings.facility', 'bookings.owner',
        ])->findOrFail($id);

        $data = $this->detailData($association);
        $data['association_settings'] = \App\Support\BuildingTerminology::labels(Setting::getByKey('association_settings', []));

        $data['meetings'] = \App\Models\Meeting::where('association_id', $id)
            ->orderByDesc('scheduled_at')->limit(50)->get();

        $invoiceRelations = [
            'association:id,name,name_en',
            'property:id,name,association_id',
            'owner:id,account_number,full_name,national_id,phone,email',
            'unit:id,property_id,unit_number,unit_code',
            'unit.property:id,name,association_id',
        ];
        $associationInvoiceScope = function ($q) use ($id) {
            $q->where('association_id', $id)
              ->orWhereHas('property', fn($q2) => $q2->where('association_id', $id))
              ->orWhereHas('unit.property', fn($q2) => $q2->where('association_id', $id));
        };
        $formatInvoice = function (Invoice $invoice) {
            $arr = $invoice->toArray();
            $arr['owner_name'] = $invoice->owner?->full_name ?? '-';
            $arr['property_name'] = $invoice->property?->name ?? $invoice->unit?->property?->name ?? '-';
            $arr['unit_number'] = $invoice->unit?->unit_number ?? $invoice->unit?->unit_code ?? '-';

            return $arr;
        };

        $associationOwnerIds = Owner::query()
            ->whereHas('properties', fn($q) => $q->where('association_id', $id))
            ->orWhereHas('units.property', fn($q) => $q->where('association_id', $id))
            ->pluck('id');

        $associationInvoices = Invoice::with($invoiceRelations)
            ->where($associationInvoiceScope)
            ->whereNull('owner_id')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map($formatInvoice);

        $ownerInvoices = Invoice::with($invoiceRelations)
            ->where(function ($q) use ($id, $associationOwnerIds, $associationInvoiceScope) {
                $q->whereIn('owner_id', $associationOwnerIds)
                  ->orWhere(function ($q2) use ($associationInvoiceScope) {
                      $q2->whereNotNull('owner_id')->where($associationInvoiceScope);
                  });
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map($formatInvoice);

        $data['association_invoices'] = $associationInvoices;
        $data['owner_invoices'] = $ownerInvoices;
        $data['invoices'] = collect($associationInvoices->all())
            ->merge($ownerInvoices->all())
            ->unique('id')
            ->values();

        $data['contracts'] = \App\Models\Contract::where(function ($q) use ($id) {
            $q->where('association_id', $id)
              ->orWhereHas('property', fn($q2) => $q2->where('association_id', $id))
              ->orWhereHas('unit', fn($q2) => $q2->whereHas('property', fn($q3) => $q3->where('association_id', $id)));
        })->orderByDesc('id')->limit(50)->get();

        $data['maintenance_requests'] = \App\Models\MaintenanceRequest::where(function ($q) use ($id) {
            $q->where('association_id', $id)
              ->orWhereHas('property', fn($q2) => $q2->where('association_id', $id))
              ->orWhereHas('unit', fn($q2) => $q2->whereHas('property', fn($q3) => $q3->where('association_id', $id)));
        })->with(['owner', 'unit'])->orderByDesc('id')->limit(50)->get();

        $legalCases = \App\Models\LegalCase::with(['owner', 'property', 'unit.property'])
            ->where(function ($q) use ($id) {
                $q->where('association_id', $id)
                  ->orWhereHas('property', fn($q2) => $q2->where('association_id', $id))
                  ->orWhereHas('unit', fn($q2) => $q2->whereHas('property', fn($q3) => $q3->where('association_id', $id)));
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function ($case) {
                $arr = $case->toArray();
                $arr['owner_name'] = $case->owner?->full_name ?? '-';
                $arr['property_name'] = $case->property?->name ?? $case->unit?->property?->name ?? '-';
                return $arr;
            });
        $data['legal_cases'] = $legalCases;

        $data['stats'] = [
            'properties' => ['total' => count($data['properties'] ?? [])],
            'facilities' => [
                'total' => count($data['facilities'] ?? []),
                'bookable' => collect($data['facilities'] ?? [])->where('is_bookable', true)->count(),
                'active' => collect($data['facilities'] ?? [])->where('is_active', true)->count(),
            ],
            'meetings' => [
                'total' => count($data['meetings'] ?? []),
                'scheduled' => collect($data['meetings'])->where('status', 'scheduled')->count(),
            ],
            'invoices' => [
                'total' => count($data['invoices'] ?? []),
                'total_amount' => collect($data['invoices'])->sum('total_amount'),
            ],
            'association_invoices' => [
                'total' => $associationInvoices->count(),
                'total_amount' => $associationInvoices->sum('total_amount'),
            ],
            'owner_invoices' => [
                'total' => $ownerInvoices->count(),
                'total_amount' => $ownerInvoices->sum('total_amount'),
            ],
            'maintenance' => [
                'total' => count($data['maintenance_requests'] ?? []),
                'open' => collect($data['maintenance_requests'])->where('status', 'open')->count(),
                'in_progress' => collect($data['maintenance_requests'])->where('status', 'in_progress')->count(),
                'completed' => collect($data['maintenance_requests'])->where('status', 'completed')->count(),
            ],
            'contracts' => [
                'total' => count($data['contracts'] ?? []),
                'active' => collect($data['contracts'])->where('status', 'active')->count(),
            ],
            'legal_cases' => ['total' => count($legalCases)],
            'bookings_today' => \App\Models\Booking::where('association_id', $id)
                ->whereDate('starts_at', today())->where('status', 'approved')->count(),
        ];

        return response()->json(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $association = Association::findOrFail($id);
        $this->castBooleans($request);
        $this->normalizeLocationInput($request, $association);
        $this->normalizeIbanInput($request);
        $data = $request->validate($this->validationRules($request, true, $association), self::arMessages());
        $data = $this->canonicalizeLocationData($data, $association);

        $logoPath = $this->handleLogo($request, $association);
        if ($logoPath) {
            $data['logo'] = $logoPath;
        } else {
            unset($data['logo']);
        }

        $association->update($data);
        $endowment = app(AssociationContext::class)->isEndowments();
        ActivityLog::record('association', $id, 'updated', $endowment ? 'تم تحديث بيانات الوقف' : 'تم تحديث بيانات الجمعية');

        return response()->json([
            'message' => $endowment ? 'تم تحديث بيانات الوقف بنجاح' : 'تم تحديث بيانات الجمعية بنجاح',
            'data'    => $this->detailData($association->fresh()->load(['manager', 'city', 'district'])),
        ]);
    }

    public function toggleStatus(int $id): JsonResponse
    {
        $a = Association::findOrFail($id);
        $oldStatus = $a->status;
        $a->status = $a->status === 'active' ? 'inactive' : 'active';
        $a->save();
        ActivityLog::record('association', $id, 'status_changed', $a->status === 'active' ? 'تم تفعيل الجمعية' : 'تم إيقاف الجمعية', ['status' => $oldStatus], ['status' => $a->status]);

        return response()->json([
            'message' => $a->status === 'active' ? 'تم تفعيل الجمعية بنجاح' : 'تم إيقاف الجمعية بنجاح',
            'data'    => $a->fresh()->load(['manager', 'city', 'district']),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $association = Association::findOrFail($id);
        $this->guardWorkspaceOrigins([$id]);

        $settings = Setting::getByKey('association_settings', []);
        $protectionEnabled = $settings['delete_protection'] ?? true;

        if ($protectionEnabled) {
            $hasProperties = $association->properties()->exists();
            $reasons = [];
            if ($hasProperties) {
                $reasons[] = 'properties';
            }
            if ($reasons) {
                return response()->json([
                    'message'   => 'لا يمكن حذف الجمعية لوجود بيانات مرتبطة بها. يرجى حذف البيانات المرتبطة أولاً أو تعطيل حماية الحذف من الإعدادات.',
                    'protected' => true,
                    'reasons'   => $reasons,
                ], 422);
            }
        }

        ActivityLog::record('association', $id, 'deleted', 'تم حذف الجمعية');
        $association->delete();
        return response()->json(['message' => 'تم حذف الجمعية بنجاح']);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:associations,id'],
        ]);
        $this->guardWorkspaceOrigins($data['ids']);
        if ((Setting::getByKey('association_settings', [])['delete_protection'] ?? true)
            && \App\Models\Property::whereIn('association_id', $data['ids'])->exists()) {
            return response()->json(['message' => 'لا يمكن حذف جمعيات تحتوي مباني مرتبطة', 'protected' => true], 422);
        }
        $count = Association::whereIn('id', $data['ids'])->delete();
        return response()->json(['message' => "تم حذف {$count} جمعيات بنجاح", 'count' => $count]);
    }

    private function guardWorkspaceOrigins(array $ids): void
    {
        $endowment = app(AssociationContext::class)->isEndowments();
        $tables = $endowment
            ? array_diff(\App\Scopes\AssociationScope::DIRECT, ['activity_logs', 'notifications'])
            : ['owners', 'tenants', 'association_managers', 'property_managers', 'legal_representatives', 'vouchers', 'approval_requests'];
        foreach ($tables as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->whereIn('association_id', $ids)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'association' => $endowment ? 'لا يمكن حذف الوقف مع وجود سجلات مرتبطة به' : 'الجمعية تحتوي سجلات مرتبطة؛ لا يمكن حذفها مع وجود هذه البيانات',
                ]);
            }
        }
    }

    public function bulkUpdateStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids'    => ['required', 'array', 'min:1'],
            'ids.*'  => ['integer', 'exists:associations,id'],
            'status' => ['required', 'string', 'in:active,inactive,draft'],
        ]);
        $count = Association::whereIn('id', $data['ids'])->update(['status' => $data['status']]);
        return response()->json(['message' => "تم تحديث حالة {$count} جمعيات بنجاح", 'count' => $count]);
    }
}
