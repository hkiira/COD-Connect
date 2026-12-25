<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Models\AccountUser;
use App\Models\BrandSource;
use App\Models\City;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderImportBatch;
use App\Models\OrderImportRow;
use App\Models\OrderImportTemplate;
use App\Models\Product;
use App\Models\ProductVariationAttribute;
use App\Models\Warehouse;
use DateTimeInterface;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class OrderImportService
{
    private const MAX_ROWS = 5000;

    /** Canonical field => TikTok/English/French/Arabic header aliases. */
    private const FIELD_ALIASES = [
        'external_id' => ['lead id', 'lead_id', 'id lead', 'leadid', 'tiktok lead id', 'معرف العميل المحتمل', 'رقم العميل المحتمل'],
        'lead_date' => ['created time', 'created_time', 'created at', 'date', 'submitted at', 'date de creation', 'date de création', 'date de soumission', 'تاريخ الإنشاء', 'تاريخ الارسال'],
        'name' => ['name', 'full name', 'fullname', 'contact name', 'nom', 'nom complet', 'الاسم', 'اسم العميل'],
        'phone' => ['phone', 'phone number', 'telephone', 'téléphone', 'mobile', 'mobile phone', 'numéro de téléphone', 'numero de telephone', 'رقم الهاتف', 'الهاتف', 'تلفون'],
        'email' => ['email', 'email address', 'e-mail', 'courriel', 'البريد الإلكتروني', 'البريد الالكتروني'],
        'city' => ['city', 'town', 'ville', 'المدينة', 'مدينة'],
        'address' => ['address', 'full address', 'adresse', 'العنوان'],
        'lead_source' => ['source', 'lead source', 'المصدر'],
        'source_action' => ['source action', 'action source', 'إجراء المصدر'],
        'ad_type' => ['ad type', 'نوع الإعلان', 'نوع الاعلان'],
        'ad_account' => ['ad account', 'ad account name', 'حساب إعلانات', 'حساب الاعلانات'],
        'business_account' => ['business account', 'الحساب التجاري'],
        'campaign_id' => ['campaign id', 'campaign_id', 'campaignid'],
        'campaign_name' => ['campaign name', 'campaign_name', 'campaign'],
        'adgroup_id' => ['adgroup id', 'ad group id', 'adgroup_id', 'adset id'],
        'adgroup_name' => ['adgroup name', 'ad group name', 'adgroup_name', 'adset name'],
        'ad_id' => ['ad id', 'ad_id', 'adid'],
        'ad_name' => ['ad name', 'ad_name'],
        'form_id' => ['form id', 'form_id', 'formid'],
        'form_name' => ['form name', 'form_name'],
        'requested_size' => ['size', 'requested size', 'اختر القياس الذي تريد', 'إختر القياس الذي تريد', 'اختر المقاس', 'المقاس', 'القياس'],
        'requested_color' => ['color', 'colour', 'requested color', 'اختر اللون الذي تريد', 'إختر اللون الذي تريد', 'اختر اللون', 'اللون'],
        'product_reference' => ['product', 'product name', 'product id', 'product code', 'product reference', 'reference', 'sku', 'item', 'article', 'المنتج', 'اسم المنتج', 'مرجع المنتج'],
        'quantity' => ['quantity', 'qty', 'quantity ordered', 'عدد', 'الكمية'],
        'price' => ['price', 'unit price', 'selling price', 'prix', 'الثمن', 'السعر'],
        'appointment_scheduled' => ['appointment scheduled', 'appointment', 'rendez-vous', 'موعد'],
        'ai_overview' => ['ai overview', 'generated overview', 'نظرة عامة منشأة بالذكاء الاصطناعي', 'نظرة عامة مُنشأة بالذكاء الاصطناعي'],
    ];

    private const EDITABLE_FIELDS = [
        'name',
        'phone',
        'address',
        'city',
        'city_id',
        'product_id',
        'product_variation_attribute_id',
        'attributes',
        'quantity',
        'price',
        'warehouse_id',
        'brand_source_id',
        'carrier_price',
    ];

    /** @return array<string, int|null> */
    public function detectMapping(array $headers): array
    {
        $aliases = [];
        foreach (self::FIELD_ALIASES as $field => $names) {
            $aliases[$field] = array_fill_keys(array_map(fn ($name) => $this->normalizeHeader($name), $names), true);
        }

        $mapping = array_fill_keys(array_keys(self::FIELD_ALIASES), null);
        foreach ($headers as $index => $header) {
            $normalized = $this->normalizeHeader((string) $header);
            foreach ($aliases as $field => $fieldAliases) {
                if ($mapping[$field] === null && $normalized !== '' && isset($fieldAliases[$normalized])) {
                    $mapping[$field] = $index;
                }
            }
        }

        return $mapping;
    }

    /** @param array<string, mixed> $mapping */
    public function sanitizeMapping(array $mapping, int $columnCount): array
    {
        $clean = array_fill_keys(array_keys(self::FIELD_ALIASES), null);
        foreach ($clean as $field => $_value) {
            $index = $mapping[$field] ?? null;
            if (is_numeric($index) && (int) $index >= 0 && (int) $index < $columnCount) {
                $clean[$field] = (int) $index;
            }
        }

        return $clean;
    }

    /** @param array<string, mixed>|null $mapping @param array<string, mixed>|null $defaults */
    public function upload(UploadedFile $file, int $accountId, ?array $defaults = null, ?array $mapping = null, ?int $createdBy = null, ?int $templateId = null): OrderImportBatch
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($extension, ['xlsx', 'csv'], true)) {
            throw new \InvalidArgumentException('Only .xlsx and .csv files are supported for this import.');
        }

        [$headers, $rows] = $extension === 'csv'
            ? $this->readCsvFile($file)
            : $this->readFile($file);
        if ($rows === []) {
            throw new \InvalidArgumentException('No order rows were found below the header row.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('A maximum of 5,000 rows can be imported per file.');
        }

        $template = null;
        if ($templateId !== null) {
            $template = OrderImportTemplate::query()
                ->where('account_id', $accountId)
                ->findOrFail($templateId);
        }

        $providedMapping = $mapping !== null;
        if ($providedMapping) {
            $resolvedMapping = $this->sanitizeMapping($mapping, count($headers));
            $mappingSource = 'manual';
        } elseif ($template) {
            $resolvedMapping = $this->resolveMappingFromTemplate($template, $headers);
            $mappingSource = 'template';
        } else {
            $resolvedMapping = $this->sanitizeMapping($this->detectMapping($headers), count($headers));
            $mappingSource = 'automatic';
        }

        $templateDefaults = $template ? $this->templateDefaults($template) : [];
        $resolvedDefaults = $this->normalizeDefaults(array_merge($templateDefaults, $defaults ?? []));

        $batch = OrderImportBatch::create([
            'account_id' => $accountId,
            'created_by_account_user_id' => $createdBy,
            'source' => $extension === 'csv' ? 'csv' : 'tiktok',
            'original_filename' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'source_sheet' => $extension === 'csv' ? 'csv' : 'lead_generation',
            'headers' => $headers,
            'mapping' => $resolvedMapping,
            'mapping_source' => $mappingSource,
            'defaults' => $resolvedDefaults,
            'status' => OrderImportBatch::STATUS_DRAFT,
        ]);

        foreach ($rows as $index => $values) {
            $normalized = $this->buildNormalized($headers, $values, $resolvedMapping, $resolvedDefaults);
            $batch->rows()->create([
                'row_number' => $index + 2,
                'external_id' => $normalized['external_id'] ?: null,
                'raw_data' => $this->rawData($headers, $values),
                'normalized_data' => $normalized,
                'quantity' => max(1, (int) ($normalized['quantity'] ?? 1)),
                'status' => OrderImportRow::STATUS_UNPREPARED,
            ]);
        }

        $this->validateBatch($batch);

        return $batch->fresh(['rows']);
    }

    /** @return Collection<int, OrderImportTemplate> */
    public function listTemplates(int $accountId): Collection
    {
        return OrderImportTemplate::query()
            ->where('account_id', $accountId)
            ->orderBy('name')
            ->get();
    }

    /** @param array<string, mixed> $data */
    public function saveTemplate(int $accountId, array $data, ?int $createdBy = null): OrderImportTemplate
    {
        $validated = Validator::make($data, [
            'name' => [
                'required',
                'string',
                'max:120',
                Rule::unique('order_import_templates', 'name')->where('account_id', $accountId),
            ],
            'source' => ['nullable', 'string', 'max:40'],
            'mapping' => ['required', 'array'],
            'header_mapping' => ['nullable', 'array'],
            'headers' => ['nullable', 'array'],
            'default_warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('account_id', $accountId)],
            'default_brand_source_id' => ['nullable', 'integer', Rule::exists('brand_source', 'id')->where('account_id', $accountId)],
            'default_carrier_price' => ['nullable', 'numeric', 'min:0'],
        ])->validate();

        $mapping = $this->sanitizeTemplateMapping((array) $validated['mapping']);
        $headerMapping = $this->buildHeaderMapping(
            (array) ($validated['header_mapping'] ?? []),
            (array) ($validated['headers'] ?? []),
            $mapping
        );

        return OrderImportTemplate::query()->create([
            'account_id' => $accountId,
            'name' => trim((string) $validated['name']),
            'source' => trim((string) ($validated['source'] ?? 'csv')) ?: 'csv',
            'mapping' => $mapping,
            'header_mapping' => $headerMapping ?: null,
            'default_warehouse_id' => !empty($validated['default_warehouse_id']) ? (int) $validated['default_warehouse_id'] : null,
            'default_brand_source_id' => !empty($validated['default_brand_source_id']) ? (int) $validated['default_brand_source_id'] : null,
            'default_carrier_price' => isset($validated['default_carrier_price']) && $validated['default_carrier_price'] !== ''
                ? max(0, (float) $validated['default_carrier_price'])
                : 0,
            'created_by_account_user_id' => $createdBy,
        ]);
    }

    /** @param array<string, mixed> $data */
    public function updateTemplate(OrderImportTemplate $template, array $data): OrderImportTemplate
    {
        $accountId = (int) $template->account_id;

        $validated = Validator::make($data, [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:120',
                Rule::unique('order_import_templates', 'name')
                    ->where('account_id', $accountId)
                    ->ignore($template->id),
            ],
            'source' => ['sometimes', 'nullable', 'string', 'max:40'],
            'mapping' => ['sometimes', 'required', 'array'],
            'header_mapping' => ['sometimes', 'nullable', 'array'],
            'headers' => ['nullable', 'array'],
            'default_warehouse_id' => ['sometimes', 'nullable', 'integer', Rule::exists('warehouses', 'id')->where('account_id', $accountId)],
            'default_brand_source_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brand_source', 'id')->where('account_id', $accountId)],
            'default_carrier_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ])->validate();

        $updates = [];
        if (array_key_exists('name', $validated)) {
            $updates['name'] = trim((string) $validated['name']);
        }
        if (array_key_exists('source', $validated)) {
            $updates['source'] = trim((string) ($validated['source'] ?? 'csv')) ?: 'csv';
        }
        if (array_key_exists('mapping', $validated)) {
            $updates['mapping'] = $this->sanitizeTemplateMapping((array) $validated['mapping']);
        }
        if (array_key_exists('header_mapping', $validated) || array_key_exists('headers', $validated)) {
            $mappingForHeaders = $updates['mapping'] ?? (array) ($template->mapping ?? []);
            $headerMapping = $this->buildHeaderMapping(
                (array) ($validated['header_mapping'] ?? ($template->header_mapping ?? [])),
                (array) ($validated['headers'] ?? []),
                $mappingForHeaders
            );
            $updates['header_mapping'] = $headerMapping ?: null;
        }
        if (array_key_exists('default_warehouse_id', $validated)) {
            $updates['default_warehouse_id'] = !empty($validated['default_warehouse_id']) ? (int) $validated['default_warehouse_id'] : null;
        }
        if (array_key_exists('default_brand_source_id', $validated)) {
            $updates['default_brand_source_id'] = !empty($validated['default_brand_source_id']) ? (int) $validated['default_brand_source_id'] : null;
        }
        if (array_key_exists('default_carrier_price', $validated)) {
            $updates['default_carrier_price'] = $validated['default_carrier_price'] !== null && $validated['default_carrier_price'] !== ''
                ? max(0, (float) $validated['default_carrier_price'])
                : 0;
        }

        if ($updates !== []) {
            $template->update($updates);
        }

        return $template->fresh();
    }

    public function deleteTemplate(OrderImportTemplate $template): void
    {
        $template->delete();
    }

    public function applyTemplate(OrderImportBatch $batch, OrderImportTemplate $template): OrderImportBatch
    {
        if ((int) $template->account_id !== (int) $batch->account_id) {
            throw new \InvalidArgumentException('The template does not belong to this account.');
        }

        $headers = array_values((array) ($batch->headers ?? []));
        $resolvedMapping = $this->resolveMappingFromTemplate($template, $headers);
        $mergedDefaults = array_merge(
            $this->normalizeDefaults($batch->defaults ?? []),
            $this->templateDefaults($template)
        );

        $batch->fill([
            'mapping' => $resolvedMapping,
            'mapping_source' => 'template',
            'defaults' => $mergedDefaults,
        ])->save();

        $batch->rows()->where('status', '!=', OrderImportRow::STATUS_CREATED)->chunkById(200, function ($rows) use ($headers, $resolvedMapping, $mergedDefaults) {
            foreach ($rows as $row) {
                $values = $this->valuesFromRaw($headers, $row->raw_data ?? []);
                $row->normalized_data = $this->buildNormalized($headers, $values, $resolvedMapping, $mergedDefaults);
                $row->external_id = $row->normalized_data['external_id'] ?: null;
                $row->quantity = max(1, (int) ($row->normalized_data['quantity'] ?? 1));
                $row->price = $row->normalized_data['price'];
                $row->product_id = null;
                $row->product_variation_attribute_id = null;
                $row->city_id = null;
                $row->status = OrderImportRow::STATUS_UNPREPARED;
                $row->errors = null;
                $row->save();
            }
        });

        $this->validateBatch($batch);

        return $batch->fresh(['rows']);
    }

    /**
     * Transactionally update up to 500 non-created rows with shared field values,
     * re-validate all updated rows, and re-check batch duplicates.
     *
     * @param  array<int, int|string>  $rowIds
     * @param  array<string, mixed>  $changes
     */
    public function bulkUpdateRows(OrderImportBatch $batch, array $rowIds, array $changes): OrderImportBatch
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $rowIds), fn (int $id) => $id > 0)));
        if ($ids === []) {
            throw new \InvalidArgumentException('At least one row ID is required.');
        }
        if (count($ids) > 500) {
            throw new \InvalidArgumentException('A maximum of 500 rows can be updated at once.');
        }

        $allowed = [
            'product_id',
            'product_variation_attribute_id',
            'attributes',
            'city_id',
            'city',
            'warehouse_id',
            'brand_source_id',
            'carrier_price',
            'price',
            'quantity',
        ];
        $filtered = Arr::only($changes, $allowed);
        if ($filtered === []) {
            throw new \InvalidArgumentException('No updatable fields were provided.');
        }

        DB::transaction(function () use ($batch, $ids, $filtered) {
            $rows = $batch->rows()
                ->whereIn('id', $ids)
                ->where('status', '!=', OrderImportRow::STATUS_CREATED)
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                $data = $row->normalized_data ?? [];
                $overrides = array_values(array_unique((array) ($data['defaults_overrides'] ?? [])));

                $previousProductId = !empty($data['product_id']) ? (int) $data['product_id'] : null;

                foreach ($filtered as $field => $value) {
                    if (in_array($field, ['city_id', 'product_id', 'product_variation_attribute_id', 'warehouse_id', 'brand_source_id'], true)) {
                        $value = ($value === '' || $value === null) ? null : (int) $value;
                    } elseif ($field === 'quantity') {
                        $value = ($value === '' || $value === null) ? null : (int) $value;
                    } elseif (in_array($field, ['price', 'carrier_price'], true)) {
                        $value = ($value === '' || $value === null) ? null : (float) str_replace(',', '.', (string) $value);
                    } elseif ($field === 'attributes') {
                        $value = collect((array) $value)->map(fn ($id) => (int) $id)->filter()->sort()->values()->all();
                    } elseif (is_string($value)) {
                        $value = trim($value);
                    }

                    $data[$field] = $value;

                    if (in_array($field, ['warehouse_id', 'brand_source_id', 'carrier_price'], true) && !in_array($field, $overrides, true)) {
                        $overrides[] = $field;
                    }
                }

                // Clear stale variant when product changes without a new explicit variant.
                if (array_key_exists('product_id', $filtered)
                    && !array_key_exists('product_variation_attribute_id', $filtered)
                    && !array_key_exists('attributes', $filtered)
                    && (int) ($data['product_id'] ?? 0) !== (int) ($previousProductId ?? 0)) {
                    $data['product_variation_attribute_id'] = null;
                    $data['attributes'] = [];
                }

                $data['defaults_overrides'] = $overrides;
                $this->saveNormalized($row, $data);
            }

            $this->validateBatch($batch);
        });

        return $batch->fresh(['rows']);
    }

    /** @param array<string, mixed> $defaults */
    public function applyDefaults(OrderImportBatch $batch, array $defaults): void
    {
        $merged = array_merge($this->normalizeDefaults($batch->defaults ?? []), $this->normalizeDefaults($defaults));
        $batch->defaults = $merged;
        $batch->save();

        $batch->rows()->where('status', '!=', OrderImportRow::STATUS_CREATED)->chunkById(200, function ($rows) use ($merged) {
            foreach ($rows as $row) {
                $data = $row->normalized_data ?? [];
                $overrides = array_values(array_unique((array) ($data['defaults_overrides'] ?? [])));
                foreach (['warehouse_id', 'brand_source_id', 'carrier_price'] as $field) {
                    if (!in_array($field, $overrides, true)) {
                        $data[$field] = $merged[$field] ?? null;
                    }
                }
                $this->saveNormalized($row, $data);
            }
        });
    }

    public function updateMapping(OrderImportBatch $batch, array $mapping): OrderImportBatch
    {
        $headers = array_values((array) ($batch->headers ?? []));
        $resolved = $this->sanitizeMapping($mapping, count($headers));
        $batch->fill(['mapping' => $resolved, 'mapping_source' => 'manual'])->save();

        $defaults = $this->normalizeDefaults($batch->defaults ?? []);
        $batch->rows()->where('status', '!=', OrderImportRow::STATUS_CREATED)->chunkById(200, function ($rows) use ($batch, $headers, $resolved, $defaults) {
            foreach ($rows as $row) {
                $values = $this->valuesFromRaw($headers, $row->raw_data ?? []);
                $row->normalized_data = $this->buildNormalized($headers, $values, $resolved, $defaults);
                $row->external_id = $row->normalized_data['external_id'] ?: null;
                $row->quantity = max(1, (int) ($row->normalized_data['quantity'] ?? 1));
                $row->price = $row->normalized_data['price'];
                $row->product_id = null;
                $row->product_variation_attribute_id = null;
                $row->city_id = null;
                $row->status = OrderImportRow::STATUS_UNPREPARED;
                $row->errors = null;
                $row->save();
            }
        });

        $this->validateBatch($batch);

        return $batch->fresh(['rows']);
    }

    public function updateRow(OrderImportBatch $batch, OrderImportRow $row, array $payload): OrderImportRow
    {
        if ((int) $row->batch_id !== (int) $batch->id) {
            throw new \InvalidArgumentException('The import row does not belong to this batch.');
        }
        if ($row->status === OrderImportRow::STATUS_CREATED) {
            throw new \InvalidArgumentException('A created row can no longer be edited.');
        }

        $data = $row->normalized_data ?? [];
        $overrides = array_values(array_unique((array) ($data['defaults_overrides'] ?? [])));

        foreach (self::EDITABLE_FIELDS as $field) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            $value = $payload[$field];
            if ($field === 'phone') {
                $value = CustomerIdentityService::normalizePhone((string) $value);
            } elseif (in_array($field, ['city_id', 'product_id', 'product_variation_attribute_id', 'warehouse_id', 'brand_source_id'], true)) {
                $value = ($value === '' || $value === null) ? null : (int) $value;
            } elseif ($field === 'quantity') {
                $value = ($value === '' || $value === null) ? null : (int) $value;
            } elseif (in_array($field, ['price', 'carrier_price'], true)) {
                $value = ($value === '' || $value === null) ? null : (float) str_replace(',', '.', (string) $value);
            } elseif ($field === 'attributes') {
                $value = collect((array) $value)->map(fn ($id) => (int) $id)->filter()->sort()->values()->all();
            } else {
                $value = is_string($value) ? trim($value) : $value;
            }
            $data[$field] = $value;

            if (in_array($field, ['warehouse_id', 'brand_source_id', 'carrier_price'], true) && !in_array($field, $overrides, true)) {
                $overrides[] = $field;
            }
        }

        if (isset($payload['city']) && is_array($payload['city'])) {
            $data['city'] = trim((string) ($payload['city']['title'] ?? $payload['city']['label'] ?? $data['city'] ?? ''));
            $data['city_id'] = isset($payload['city']['id']) ? (int) $payload['city']['id'] : ($data['city_id'] ?? null);
        }
        if (isset($payload['product']) && is_array($payload['product'])) {
            $data['product_id'] = isset($payload['product']['id']) ? (int) $payload['product']['id'] : ($data['product_id'] ?? null);
        }
        if (isset($payload['variant']) && is_array($payload['variant'])) {
            $data['product_variation_attribute_id'] = isset($payload['variant']['id']) ? (int) $payload['variant']['id'] : ($data['product_variation_attribute_id'] ?? null);
            $data['attributes'] = collect((array) ($payload['variant']['attributes'] ?? $data['attributes'] ?? []))->map(fn ($id) => (int) $id)->filter()->sort()->values()->all();
        }

        $data['defaults_overrides'] = $overrides;
        $this->saveNormalized($row, $data);
        $this->validateRow($batch, $row);
        $this->markDuplicateForRow($batch, $row);
        $this->refreshBatchStatus($batch);

        return $row->fresh(['product', 'variation.variationAttribute.childVariationAttributes.attribute', 'city']);
    }

    public function validateBatch(OrderImportBatch $batch): OrderImportBatch
    {
        $rows = $batch->rows()->orderBy('row_number')->get();
        foreach ($rows as $row) {
            if ($row->status === OrderImportRow::STATUS_CREATED) {
                continue;
            }
            $this->validateRow($batch, $row);
        }
        $this->markDuplicates($batch, $rows);
        $this->refreshBatchStatus($batch);

        return $batch->fresh(['rows']);
    }

    /** @param array<int, mixed>|null $rowIds @param array<int, mixed> $forceRowIds */
    public function createOrders(OrderImportBatch $batch, array $defaults = [], ?array $rowIds = null, array $forceRowIds = [], bool $forceAll = false): array
    {
        if ($defaults !== []) {
            $this->applyDefaults($batch, $defaults);
        }
        $this->validateBatch($batch);

        $query = $batch->rows()->orderBy('row_number');
        if ($rowIds !== null) {
            $query->whereIn('id', array_map('intval', $rowIds));
        } else {
            $query->whereIn('status', [OrderImportRow::STATUS_READY, OrderImportRow::STATUS_DUPLICATE]);
        }

        $forceIds = array_map('intval', $forceRowIds);
        $actorId = getAccountUser()?->id;
        $sourceKey = (string) ($batch->source ?: 'excel');
        $sourceLabel = $sourceKey === 'tiktok' ? 'TikTok' : 'Excel';

        return \App\Services\Notifications\OrderNotificationContext::batch(
            function () use ($batch, $query, $forceIds, $forceAll, $sourceKey, $sourceLabel) {
                $created = [];
                $skipped = [];
                $failed = [];

                foreach ($query->get() as $row) {
                    if ($row->order_id || $row->status === OrderImportRow::STATUS_CREATED) {
                        $skipped[] = ['row_id' => $row->id, 'reason' => 'already_created', 'order_id' => $row->order_id];
                        continue;
                    }

                    $force = $forceAll || in_array((int) $row->id, $forceIds, true);
                    if ($row->status === OrderImportRow::STATUS_DUPLICATE && !$force) {
                        $skipped[] = ['row_id' => $row->id, 'reason' => 'duplicate', 'errors' => $row->errors ?? []];
                        continue;
                    }
                    if ($row->status !== OrderImportRow::STATUS_READY && $row->status !== OrderImportRow::STATUS_DUPLICATE) {
                        $failed[] = ['row_id' => $row->id, 'reason' => 'not_ready', 'errors' => $row->errors ?? []];
                        continue;
                    }

                    try {
                        $orderId = $this->createOrderForRow($batch, $row, $force);
                        $row->update([
                            'status' => OrderImportRow::STATUS_CREATED,
                            'order_id' => $orderId,
                            'errors' => null,
                        ]);
                        $created[] = ['row_id' => $row->id, 'order_id' => $orderId];
                        \App\Services\Notifications\OrderNotificationContext::recordExternalOrderCreated(
                            orderId: (int) $orderId,
                            accountId: (int) $batch->account_id,
                            sourceKey: $sourceKey,
                            sourceLabel: $sourceLabel,
                        );
                    } catch (Throwable $exception) {
                        $errors = [['code' => 'create_failed', 'message' => $exception->getMessage()]];
                        $row->update(['status' => OrderImportRow::STATUS_ERROR, 'errors' => $errors]);
                        $failed[] = ['row_id' => $row->id, 'reason' => 'create_failed', 'errors' => $errors];
                    }
                }

                $this->refreshBatchStatus($batch);

                return [
                    'created' => $created,
                    'skipped' => $skipped,
                    'failed' => $failed,
                    'counts' => [
                        'created' => count($created),
                        'skipped' => count($skipped),
                        'failed' => count($failed),
                    ],
                    'batch' => $batch->fresh(['rows']),
                ];
            },
            excludeActorId: $actorId ? (int) $actorId : null,
            external: false,
            source: $sourceKey,
        );
    }

    public function batchPayload(OrderImportBatch $batch, mixed $paginator = null): array
    {
        $rows = $paginator ? $paginator->getCollection() : $batch->rows()->orderBy('row_number')->get();
        $rows->loadMissing(['product.price', 'variation.variationAttribute.childVariationAttributes.attribute', 'city']);
        $trustByPhone = $this->batchCustomerTrustByPhone((int) $batch->account_id, $rows);

        return [
            'id' => $batch->id,
            'filename' => $batch->original_filename,
            'original_filename' => $batch->original_filename,
            'source' => $batch->source,
            'source_sheet' => $batch->source_sheet,
            'headers' => $batch->headers ?? [],
            'mapping' => $batch->mapping ?? [],
            'mapping_source' => $batch->mapping_source,
            'defaults' => $batch->defaults ?? [],
            'status' => $batch->status,
            'totals' => $this->totals($batch),
            'created_order_ids' => $batch->rows()->whereNotNull('order_id')->pluck('order_id')->map(fn ($id) => (int) $id)->values()->all(),
            'created_at' => optional($batch->created_at)->toIso8601String(),
            'updated_at' => optional($batch->updated_at)->toIso8601String(),
            'rows' => $rows->map(function (OrderImportRow $row) use ($trustByPhone) {
                $phone = CustomerIdentityService::normalizePhone((string) ($row->normalized_data['phone'] ?? ''));
                $trust = $phone !== '' ? ($trustByPhone[$phone] ?? null) : null;
                return $this->rowPayload($row, $trust);
            })->values()->all(),
            'pagination' => $paginator ? [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ] : null,
        ];
    }

    /** @param array<string, mixed>|null $customerTrust */
    public function rowPayload(OrderImportRow $row, ?array $customerTrust = null): array
    {
        $data = $row->normalized_data ?? [];
        $product = $row->product;
        $variation = $row->variation;

        return [
            'id' => $row->id,
            'row_number' => $row->row_number,
            'external_id' => $row->external_id,
            'raw_data' => $row->raw_data ?? [],
            'normalized_data' => $data,
            'name' => $data['name'] ?? '',
            'phone' => $data['phone'] ?? '',
            'address' => $data['address'] ?? '',
            'city_label' => $data['city'] ?? '',
            'city_id' => $row->city_id ?: ($data['city_id'] ?? null),
            'city' => $row->city ? ['id' => $row->city->id, 'title' => $row->city->title] : null,
            'product_id' => $row->product_id ?: ($data['product_id'] ?? null),
            'product' => $product ? [
                'id' => $product->id,
                'title' => $product->title,
                'reference' => $product->reference,
                'price' => $this->catalogPrice($product),
            ] : null,
            'product_variation_attribute_id' => $row->product_variation_attribute_id ?: ($data['product_variation_attribute_id'] ?? null),
            'variant' => $variation ? [
                'id' => $variation->id,
                'label' => $this->variationLabel($variation),
                'attributes' => $variation->variationAttribute?->childVariationAttributes?->pluck('attribute_id')->map(fn ($id) => (int) $id)->values()->all() ?? [],
            ] : null,
            'attributes' => array_values(array_map('intval', (array) ($data['attributes'] ?? []))),
            'quantity' => (int) ($row->quantity ?: ($data['quantity'] ?? 1)),
            'price' => $row->price !== null ? (float) $row->price : ($data['price'] ?? null),
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'brand_source_id' => $data['brand_source_id'] ?? null,
            'carrier_price' => $data['carrier_price'] ?? 0,
            'requested_size' => $data['requested_size'] ?? '',
            'requested_color' => $data['requested_color'] ?? '',
            'status' => $row->status,
            'errors' => $row->errors ?? [],
            'order_id' => $row->order_id,
            'customer_trust' => $customerTrust,
        ];
    }

    /**
     * Batch-lookup customers for a set of import rows by normalized phone in 1 SQL query,
     * then enrich with CustomerIdentityService::batchCustomerMetrics().
     *
     * @param  Collection<int, OrderImportRow>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function batchCustomerTrustByPhone(int $accountId, Collection $rows): array
    {
        $phones = $rows->map(fn (OrderImportRow $row) => CustomerIdentityService::normalizePhone((string) ($row->normalized_data['phone'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($phones === []) {
            return [];
        }

        $matches = DB::table('phones')
            ->join('phoneables', function ($join) {
                $join->on('phoneables.phone_id', '=', 'phones.id')
                    ->where('phoneables.phoneable_type', '=', Customer::class);
            })
            ->join('customers', 'customers.id', '=', 'phoneables.phoneable_id')
            ->where('customers.account_id', $accountId)
            ->whereNull('customers.deleted_at')
            ->whereNull('phones.deleted_at')
            ->whereIn('phones.title', $phones)
            ->orderByDesc('customers.is_blacklisted')
            ->orderBy('customers.id')
            ->get([
                'phones.title as phone',
                'customers.id as customer_id',
                'customers.name',
                'customers.is_blacklisted',
            ]);

        if ($matches->isEmpty()) {
            return [];
        }

        $firstByPhone = [];
        foreach ($matches as $match) {
            $phone = (string) $match->phone;
            if (!isset($firstByPhone[$phone])) {
                $firstByPhone[$phone] = $match;
            }
        }

        $customerIds = array_values(array_unique(array_map(
            fn ($match) => (int) $match->customer_id,
            array_values($firstByPhone)
        )));
        $metrics = CustomerIdentityService::batchCustomerMetrics($customerIds);

        $trustByPhone = [];
        foreach ($firstByPhone as $phone => $match) {
            $customerId = (int) $match->customer_id;
            $cm = $metrics[$customerId] ?? [];
            $trustByPhone[$phone] = [
                'customer_id' => $customerId,
                'name' => $match->name,
                'is_blacklisted' => (bool) $match->is_blacklisted,
                'tier' => $cm['tier'] ?? 'Regular',
                'is_high_value_risky' => (bool) ($cm['is_high_value_risky'] ?? false),
                'trust_level' => $cm['trust_level'] ?? 'new',
                'delivered_count' => (int) ($cm['delivered_count'] ?? 0),
                'returned_count' => (int) ($cm['returned_count'] ?? 0),
                'delivery_rate' => $cm['delivery_rate'] ?? null,
                'return_rate' => (float) ($cm['return_rate'] ?? 0.0),
            ];
        }

        return $trustByPhone;
    }

    /** @return array<string, int> */
    public function totals(OrderImportBatch $batch): array
    {
        $counts = $batch->rows()
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return [
            'total' => array_sum($counts),
            'unprepared' => $counts[OrderImportRow::STATUS_UNPREPARED] ?? 0,
            'ready' => $counts[OrderImportRow::STATUS_READY] ?? 0,
            'created' => $counts[OrderImportRow::STATUS_CREATED] ?? 0,
            'error' => $counts[OrderImportRow::STATUS_ERROR] ?? 0,
            'duplicate' => $counts[OrderImportRow::STATUS_DUPLICATE] ?? 0,
        ];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function readCsvFile(UploadedFile $file): array
    {
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw new \InvalidArgumentException('The uploaded CSV file could not be read.');
        }

        // Strip UTF-8 BOM if present.
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        // Convert ISO-8859-1 / Windows-1252 CSV files to UTF-8 when needed.
        if (!mb_check_encoding($contents, 'UTF-8')) {
            $converted = @mb_convert_encoding($contents, 'UTF-8', 'Windows-1252, ISO-8859-1');
            if ($converted !== false) {
                $contents = $converted;
            }
        }

        $delimiter = $this->detectCsvDelimiter($contents);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Could not open temporary stream for CSV import.');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            $headers = [];
            $rows = [];
            while (($line = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
                if ($line === [null] || collect($line)->every(fn ($value) => trim((string) $value) === '')) {
                    continue;
                }

                if ($headers === []) {
                    foreach ($line as $index => $value) {
                        $header = trim(str_replace("\u{FEFF}", '', (string) $value));
                        $headers[] = $header !== '' ? $header : 'Column ' . ($index + 1);
                    }
                    continue;
                }

                $values = array_pad(array_slice($line, 0, count($headers)), count($headers), null);
                $values = array_map(fn ($value) => $value === null ? null : trim((string) $value), $values);
                $rows[] = $values;

                if (count($rows) > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('A maximum of 5,000 rows can be imported per file.');
                }
            }
        } finally {
            fclose($stream);
        }

        if ($headers === []) {
            throw new \InvalidArgumentException('The first row must contain column headers.');
        }

        return [$headers, $rows];
    }

    private function detectCsvDelimiter(string $contents): string
    {
        $candidates = [',', ';', "\t"];
        $lines = preg_split("/\r\n|\n|\r/", $contents) ?: [];
        $sampleLines = [];
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $sampleLines[] = $line;
                if (count($sampleLines) >= 5) {
                    break;
                }
            }
        }

        if ($sampleLines === []) {
            return ',';
        }

        $bestDelimiter = ',';
        $bestScore = -1;
        foreach ($candidates as $delimiter) {
            $headerCount = count(str_getcsv($sampleLines[0], $delimiter, '"', '\\'));
            if ($headerCount <= 1) {
                continue;
            }
            $consistent = 0;
            foreach (array_slice($sampleLines, 1) as $sampleLine) {
                if (count(str_getcsv($sampleLine, $delimiter, '"', '\\')) === $headerCount) {
                    $consistent++;
                }
            }
            $score = ($consistent * 100) + $headerCount;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDelimiter = $delimiter;
            }
        }

        return $bestDelimiter;
    }

    /** @param array<string, mixed> $mapping @return array<string, int|null> */
    private function sanitizeTemplateMapping(array $mapping): array
    {
        $clean = array_fill_keys(array_keys(self::FIELD_ALIASES), null);
        foreach ($clean as $field => $_value) {
            $index = $mapping[$field] ?? null;
            if (is_numeric($index) && (int) $index >= 0) {
                $clean[$field] = (int) $index;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $explicitHeaderMapping
     * @param  array<int, mixed>  $headers
     * @param  array<string, int|null>  $mapping
     * @return array<string, string>
     */
    private function buildHeaderMapping(array $explicitHeaderMapping, array $headers, array $mapping): array
    {
        $headerMapping = [];
        foreach (array_keys(self::FIELD_ALIASES) as $field) {
            $explicit = $explicitHeaderMapping[$field] ?? null;
            if (is_string($explicit) && trim($explicit) !== '') {
                $headerMapping[$field] = $this->normalizeHeader($explicit);
                continue;
            }
            $colIndex = $mapping[$field] ?? null;
            if ($colIndex !== null && isset($headers[$colIndex])) {
                $normalized = $this->normalizeHeader((string) $headers[$colIndex]);
                if ($normalized !== '') {
                    $headerMapping[$field] = $normalized;
                }
            }
        }

        return $headerMapping;
    }

    /** @param array<int, string> $headers @return array<string, int|null> */
    private function resolveMappingFromTemplate(OrderImportTemplate $template, array $headers): array
    {
        $headerLookup = [];
        foreach ($headers as $index => $header) {
            $normalized = $this->normalizeHeader((string) $header);
            if ($normalized !== '' && !isset($headerLookup[$normalized])) {
                $headerLookup[$normalized] = $index;
            }
        }

        $headerMapping = (array) ($template->header_mapping ?? []);
        $indexMapping = (array) ($template->mapping ?? []);
        $resolved = array_fill_keys(array_keys(self::FIELD_ALIASES), null);

        foreach (array_keys(self::FIELD_ALIASES) as $field) {
            $wantedHeader = $headerMapping[$field] ?? null;
            if (is_string($wantedHeader) && trim($wantedHeader) !== '') {
                $norm = $this->normalizeHeader($wantedHeader);
                if (isset($headerLookup[$norm])) {
                    $resolved[$field] = $headerLookup[$norm];
                    continue;
                }
            }

            $fallbackIndex = $indexMapping[$field] ?? null;
            if (is_numeric($fallbackIndex) && (int) $fallbackIndex >= 0 && (int) $fallbackIndex < count($headers)) {
                $resolved[$field] = (int) $fallbackIndex;
            }
        }

        return $resolved;
    }

    /** @return array<string, mixed> */
    private function templateDefaults(OrderImportTemplate $template): array
    {
        return array_filter([
            'warehouse_id' => $template->default_warehouse_id ?: null,
            'brand_source_id' => $template->default_brand_source_id ?: null,
            'carrier_price' => $template->default_carrier_price !== null ? (float) $template->default_carrier_price : null,
        ], fn ($value) => $value !== null);
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function readFile(UploadedFile $file): array
    {
        // Keep the parser on the PHP temp volume. This is readable by both PHP-FPM and
        // the Windows WAMP worker, while Laravel Excel still removes its temporary copy.
        config(['excel.temporary_files.local_path' => sys_get_temp_dir()]);

        // Some lead-export XLSX files store workbook relationship targets as absolute
        // package paths (for example /xl/sharedStrings.xml). PhpSpreadsheet joins these
        // to the workbook directory, which can make PHP treat them as filesystem paths.
        // Normalize those targets in a temporary copy before handing it to the parser.
        $normalizedPath = $this->normalizeWorkbookRelationshipPaths($file);

        $import = new class implements ToCollection {
            public function collection(Collection $rows): void
            {
                // PhpSpreadsheet populates the collection; no transformation is needed here.
            }
        };

        try {
            $normalizedFile = new UploadedFile(
                $normalizedPath,
                $file->getClientOriginalName(),
                $file->getClientMimeType(),
                UPLOAD_ERR_OK,
                true
            );
            $sheet = Excel::toCollection($import, $normalizedFile)->first();
        } finally {
            @unlink($normalizedPath);
        }
        if (!$sheet || $sheet->isEmpty()) {
            throw new \InvalidArgumentException('The file is empty or could not be read.');
        }

        $headers = [];
        foreach ($this->rowValues($sheet->first()) as $index => $value) {
            $header = trim($this->stringValue($value));
            $headers[] = $header !== '' ? $header : 'Column ' . ($index + 1);
        }
        if ($headers === []) {
            throw new \InvalidArgumentException('The first row must contain column headers.');
        }

        $rows = [];
        foreach ($sheet->slice(1) as $row) {
            $values = array_pad(array_slice($this->rowValues($row), 0, count($headers)), count($headers), null);
            if (collect($values)->every(fn ($value) => $this->stringValue($value) === '')) {
                continue;
            }
            $rows[] = $values;
        }

        return [$headers, $rows];
    }

    private function normalizeWorkbookRelationshipPaths(UploadedFile $file): string
    {
        $path = tempnam(sys_get_temp_dir(), 'codconnect-orders-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file for the Excel import.');
        }

        $source = new \ZipArchive();
        $destination = new \ZipArchive();
        try {
            if ($source->open($file->getRealPath()) !== true) {
                throw new \InvalidArgumentException('The uploaded Excel file could not be opened.');
            }
            if ($destination->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Could not prepare the Excel file for import.');
            }

            for ($index = 0; $index < $source->numFiles; $index++) {
                $name = $source->getNameIndex($index);
                if ($name === false) {
                    continue;
                }
                $contents = $source->getFromIndex($index);
                if ($contents === false) {
                    throw new \InvalidArgumentException('The uploaded Excel file is damaged.');
                }
                if ($name === 'xl/_rels/workbook.xml.rels') {
                    $contents = preg_replace_callback(
                        '/(Target\s*=\s*)(["\'])\/xl\/([^"\']+)\2/i',
                        static fn (array $match): string => $match[1] . $match[2] . $match[3] . $match[2],
                        $contents
                    );
                }

                if (str_ends_with($name, '/')) {
                    $destination->addEmptyDir($name);
                } else {
                    $destination->addFromString($name, $contents);
                }
            }
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        } finally {
            $source->close();
            $destination->close();
        }

        return $path;
    }

    /** @return array<int, mixed> */
    private function rowValues(mixed $row): array
    {
        return $row instanceof Collection ? $row->values()->all() : array_values((array) $row);
    }

    private function stringValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_float($value) && abs($value) >= 100000000) {
            return sprintf('%.0f', $value);
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return trim(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    private function normalizeHeader(string $header): string
    {
        $header = mb_strtolower(trim(str_replace("\u{FEFF}", '', $header)));
        $header = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $header);
        $header = strtr($header, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c']);
        $header = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $header) ?? $header;

        return preg_replace('/[^\pL\pN]+/u', '', $header) ?? $header;
    }

    /** @param array<int, string> $headers @param array<int, mixed> $values @param array<string, int|null> $mapping @param array<string, mixed> $defaults */
    private function buildNormalized(array $headers, array $values, array $mapping, array $defaults): array
    {
        $mapped = [];
        foreach ($mapping as $field => $index) {
            if ($index !== null) {
                $mapped[$field] = $this->stringValue($values[$index] ?? null);
            }
        }

        $metadata = [];
        foreach (self::FIELD_ALIASES as $field => $_aliases) {
            if (in_array($field, ['name', 'phone', 'address', 'city', 'email', 'quantity', 'price', 'product_reference'], true)) {
                continue;
            }
            $value = trim((string) ($mapped[$field] ?? ''));
            if ($value !== '' && $value !== '—') {
                $metadata[$field] = $value;
            }
        }

        $quantityRaw = trim((string) ($mapped['quantity'] ?? ''));
        $quantity = $quantityRaw === '' ? 1 : (is_numeric($quantityRaw) ? (float) str_replace(',', '.', $quantityRaw) : 0);
        $priceRaw = trim((string) ($mapped['price'] ?? ''));
        $priceValue = $priceRaw !== '' && is_numeric(str_replace(',', '.', $priceRaw)) ? (float) str_replace(',', '.', $priceRaw) : null;

        return [
            'external_id' => trim((string) ($mapped['external_id'] ?? '')),
            'lead_date' => trim((string) ($mapped['lead_date'] ?? '')),
            'name' => trim((string) ($mapped['name'] ?? '')),
            'phone' => CustomerIdentityService::normalizePhone((string) ($mapped['phone'] ?? '')),
            'email' => filter_var(trim((string) ($mapped['email'] ?? '')), FILTER_VALIDATE_EMAIL) ?: '',
            'address' => trim((string) ($mapped['address'] ?? '')),
            'city' => trim((string) ($mapped['city'] ?? '')),
            'city_id' => null,
            'requested_size' => trim((string) ($mapped['requested_size'] ?? '')),
            'requested_color' => trim((string) ($mapped['requested_color'] ?? '')),
            'product_reference' => trim((string) ($mapped['product_reference'] ?? '')),
            'product_id' => null,
            'product_variation_attribute_id' => null,
            'attributes' => [],
            'quantity' => $quantity,
            'price' => $priceValue,
            'warehouse_id' => $defaults['warehouse_id'] ?? null,
            'brand_source_id' => $defaults['brand_source_id'] ?? null,
            'carrier_price' => $defaults['carrier_price'] ?? 0,
            'defaults_overrides' => [],
            'metadata' => $metadata,
        ];
    }

    /** @param array<int, string> $headers @param array<int, mixed> $values */
    private function rawData(array $headers, array $values): array
    {
        $raw = [];
        foreach ($headers as $index => $header) {
            $key = $this->rawKey($headers, $index);
            $raw[$key] = $this->stringValue($values[$index] ?? null);
        }

        return $raw;
    }

    /** @param array<int, string> $headers */
    private function rawKey(array $headers, int $index): string
    {
        $header = $headers[$index] ?? 'Column ' . ($index + 1);
        $seen = 0;
        for ($i = 0; $i <= $index; $i++) {
            if (($headers[$i] ?? null) === $header) {
                $seen++;
            }
        }

        return $seen > 1 ? $header . ' (' . $seen . ')' : $header;
    }

    /** @param array<int, string> $headers @param array<string, mixed> $raw */
    private function valuesFromRaw(array $headers, array $raw): array
    {
        $values = [];
        foreach ($headers as $index => $_header) {
            $values[$index] = $raw[$this->rawKey($headers, $index)] ?? null;
        }

        return $values;
    }

    /** @param array<string, mixed> $defaults @return array<string, mixed> */
    private function normalizeDefaults(array $defaults): array
    {
        $carrierPrice = $defaults['carrier_price'] ?? 0;
        $carrierPrice = ($carrierPrice === '' || $carrierPrice === null || !is_numeric(str_replace(',', '.', (string) $carrierPrice)))
            ? 0
            : max(0, (float) str_replace(',', '.', (string) $carrierPrice));

        return [
            'warehouse_id' => !empty($defaults['warehouse_id']) ? (int) $defaults['warehouse_id'] : null,
            'brand_source_id' => !empty($defaults['brand_source_id']) ? (int) $defaults['brand_source_id'] : null,
            'carrier_price' => $carrierPrice,
        ];
    }

    private function saveNormalized(OrderImportRow $row, array $data): void
    {
        $row->normalized_data = $data;
        $row->external_id = trim((string) ($data['external_id'] ?? '')) ?: null;
        $row->quantity = is_numeric($data['quantity'] ?? null) ? (int) $data['quantity'] : 0;
        $row->price = isset($data['price']) && $data['price'] !== '' && $data['price'] !== null && is_numeric($data['price']) ? (float) $data['price'] : null;
        $row->product_id = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $row->product_variation_attribute_id = !empty($data['product_variation_attribute_id']) ? (int) $data['product_variation_attribute_id'] : null;
        $row->city_id = !empty($data['city_id']) ? (int) $data['city_id'] : null;
        $row->save();
    }

    private function validateRow(OrderImportBatch $batch, OrderImportRow $row): void
    {
        $data = $row->normalized_data ?? [];
        $errors = [];
        $accountId = (int) $batch->account_id;

        $data['name'] = trim((string) ($data['name'] ?? ''));
        $data['address'] = trim((string) ($data['address'] ?? ''));
        $data['phone'] = CustomerIdentityService::normalizePhone((string) ($data['phone'] ?? ''));
        if ($data['name'] === '') {
            $errors[] = ['field' => 'name', 'code' => 'missing_name', 'message' => 'Customer name is required.'];
        }
        if ($data['phone'] === '') {
            $errors[] = ['field' => 'phone', 'code' => 'missing_phone', 'message' => 'Phone number is required.'];
        } elseif (!$this->validPhone($data['phone'])) {
            $errors[] = ['field' => 'phone', 'code' => 'invalid_phone', 'message' => 'Phone number is not valid.'];
        }
        if ($data['address'] === '') {
            $errors[] = ['field' => 'address', 'code' => 'missing_address', 'message' => 'Address is required.'];
        }

        $city = null;
        if (!empty($data['city_id'])) {
            $city = City::query()->find((int) $data['city_id']);
            if (!$city) {
                $errors[] = ['field' => 'city_id', 'code' => 'invalid_city', 'message' => 'Selected city does not exist.'];
            }
        } elseif (($cityLabel = trim((string) ($data['city'] ?? ''))) !== '') {
            $city = $this->findCity($cityLabel, $accountId);
            if ($city) {
                $data['city_id'] = $city->id;
            } else {
                $errors[] = ['field' => 'city_id', 'code' => 'city_not_found', 'message' => 'City is not in the catalogue.'];
            }
        } else {
            $errors[] = ['field' => 'city_id', 'code' => 'missing_city', 'message' => 'City is required.'];
        }

        $product = null;
        if (empty($data['product_id']) && trim((string) ($data['product_reference'] ?? '')) !== '') {
            $product = $this->findProductByReference($data['product_reference'], $accountId);
            if ($product) {
                $data['product_id'] = $product->id;
            }
        }
        if (!empty($data['product_id'])) {
            $product = $this->loadOwnedProduct((int) $data['product_id'], $accountId);
            if (!$product) {
                $errors[] = ['field' => 'product_id', 'code' => 'invalid_product', 'message' => 'Product does not belong to this catalogue.'];
            }
        } else {
            $errors[] = ['field' => 'product_id', 'code' => 'missing_product', 'message' => 'Choose a product for this row.'];
        }

        $variation = null;
        if ($product) {
            $variation = $this->resolveVariation($product, $data);
            if (!$variation) {
                $errors[] = ['field' => 'product_variation_attribute_id', 'code' => 'missing_variant', 'message' => 'Choose a valid variant for this product.'];
            } else {
                $data['product_variation_attribute_id'] = $variation->id;
                $data['attributes'] = $variation->variationAttribute?->childVariationAttributes?->pluck('attribute_id')->map(fn ($id) => (int) $id)->sort()->values()->all() ?? [];
                if (($data['price'] ?? null) === null || $data['price'] === '') {
                    $data['price'] = $this->catalogPrice($product);
                }
            }
        }

        $quantity = $data['quantity'] ?? null;
        if (!is_numeric($quantity) || (int) $quantity < 1 || (float) $quantity !== (float) (int) $quantity) {
            $errors[] = ['field' => 'quantity', 'code' => 'invalid_quantity', 'message' => 'Quantity must be a positive whole number.'];
        } else {
            $data['quantity'] = (int) $quantity;
        }

        if (($data['price'] ?? null) === null || $data['price'] === '' || !is_numeric($data['price']) || (float) $data['price'] < 0) {
            $errors[] = ['field' => 'price', 'code' => 'invalid_price', 'message' => 'Price must be a positive number.'];
        } else {
            $data['price'] = (float) $data['price'];
        }

        $warehouseId = !empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;
        if (!$warehouseId || !Warehouse::query()->where('id', $warehouseId)->where('account_id', $accountId)->exists()) {
            $errors[] = ['field' => 'warehouse_id', 'code' => 'missing_warehouse', 'message' => 'Choose a warehouse before creating orders.'];
        } else {
            $data['warehouse_id'] = $warehouseId;
        }

        if (!empty($data['brand_source_id']) && !BrandSource::query()->where('id', (int) $data['brand_source_id'])->where('account_id', $accountId)->exists()) {
            $errors[] = ['field' => 'brand_source_id', 'code' => 'invalid_source', 'message' => 'Selected source does not belong to this account.'];
        }
        if (($data['carrier_price'] ?? null) === null || !is_numeric($data['carrier_price']) || (float) $data['carrier_price'] < 0) {
            $data['carrier_price'] = 0;
        }

        $row->normalized_data = $data;
        $row->external_id = trim((string) ($data['external_id'] ?? '')) ?: null;
        $row->product_id = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $row->product_variation_attribute_id = $variation?->id;
        $row->city_id = $city?->id ?: (!empty($data['city_id']) ? (int) $data['city_id'] : null);
        $row->quantity = is_numeric($data['quantity'] ?? null) ? (int) $data['quantity'] : 0;
        $row->price = isset($data['price']) && is_numeric($data['price']) ? (float) $data['price'] : null;
        $row->errors = $errors;
        $row->status = $errors === [] ? OrderImportRow::STATUS_READY : OrderImportRow::STATUS_ERROR;
        $row->save();
    }

    private function markDuplicateForRow(OrderImportBatch $batch, OrderImportRow $row): void
    {
        if ($row->status === OrderImportRow::STATUS_CREATED) {
            return;
        }

        $accountId = (int) $batch->account_id;
        $data = $row->normalized_data ?? [];
        $externalId = trim((string) ($row->external_id ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $duplicateReasons = [];

        if ($externalId !== '') {
            $duplicateExternal = OrderImportRow::query()
                ->where('batch_id', '!=', $batch->id)
                ->where('external_id', $externalId)
                ->whereHas('batch', fn ($query) => $query->where('account_id', $accountId))
                ->exists()
                || OrderImportRow::query()
                    ->where('batch_id', $batch->id)
                    ->where('row_number', '<', $row->row_number)
                    ->where('status', '!=', OrderImportRow::STATUS_CREATED)
                    ->where('external_id', $externalId)
                    ->exists();

            if ($duplicateExternal) {
                $duplicateReasons[] = ['field' => 'external_id', 'code' => 'duplicate_external_id', 'message' => 'This TikTok lead ID was already imported.'];
            }
        }

        if ($phone !== '') {
            $duplicatePhone = DB::table('orders')
                ->join('customers', 'customers.id', '=', 'orders.customer_id')
                ->join('phoneables', function ($join) {
                    $join->on('phoneables.phoneable_id', '=', 'customers.id')
                        ->where('phoneables.phoneable_type', '=', Customer::class);
                })
                ->join('phones', 'phones.id', '=', 'phoneables.phone_id')
                ->where('orders.account_id', $accountId)
                ->whereNull('orders.deleted_at')
                ->whereNull('customers.deleted_at')
                ->whereNull('phones.deleted_at')
                ->where('phones.title', $phone)
                ->exists()
                || OrderImportRow::query()
                    ->where('batch_id', $batch->id)
                    ->where('row_number', '<', $row->row_number)
                    ->where('status', '!=', OrderImportRow::STATUS_CREATED)
                    ->where('normalized_data->phone', $phone)
                    ->exists();

            if ($duplicatePhone) {
                $duplicateReasons[] = ['field' => 'phone', 'code' => 'duplicate_phone', 'message' => 'An order already exists for this phone number.'];
            }
        }

        if ($duplicateReasons !== []) {
            $row->errors = array_merge((array) ($row->errors ?? []), $duplicateReasons);
            if ($row->status === OrderImportRow::STATUS_READY) {
                $row->status = OrderImportRow::STATUS_DUPLICATE;
            }
            $row->save();
        }
    }

    /** @param \Illuminate\Support\Collection<int, OrderImportRow> $rows */
    private function markDuplicates(OrderImportBatch $batch, Collection $rows): void
    {
        $accountId = (int) $batch->account_id;
        $externalIds = $rows->pluck('external_id')->filter()->unique()->values();
        $existingExternalIds = $externalIds->isEmpty() ? collect() : OrderImportRow::query()
            ->where('batch_id', '!=', $batch->id)
            ->whereIn('external_id', $externalIds->all())
            ->whereHas('batch', fn ($query) => $query->where('account_id', $accountId))
            ->pluck('external_id')
            ->filter()
            ->unique();

        $phones = $rows->map(fn ($row) => $row->normalized_data['phone'] ?? null)->filter()->unique()->values();
        $existingPhones = $phones->isEmpty() ? collect() : DB::table('orders')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->join('phoneables', function ($join) {
                $join->on('phoneables.phoneable_id', '=', 'customers.id')
                    ->where('phoneables.phoneable_type', '=', Customer::class);
            })
            ->join('phones', 'phones.id', '=', 'phoneables.phone_id')
            ->where('orders.account_id', $accountId)
            ->whereNull('orders.deleted_at')
            ->whereNull('customers.deleted_at')
            ->whereNull('phones.deleted_at')
            ->whereIn('phones.title', $phones->all())
            ->pluck('phones.title')
            ->unique();

        $seenExternal = [];
        $seenPhones = [];
        foreach ($rows as $row) {
            if ($row->status === OrderImportRow::STATUS_CREATED) {
                continue;
            }
            $data = $row->normalized_data ?? [];
            $duplicateReasons = [];
            $externalId = trim((string) ($row->external_id ?? ''));
            $phone = trim((string) ($data['phone'] ?? ''));

            if ($externalId !== '' && (isset($seenExternal[$externalId]) || $existingExternalIds->contains($externalId))) {
                $duplicateReasons[] = ['field' => 'external_id', 'code' => 'duplicate_external_id', 'message' => 'This TikTok lead ID was already imported.'];
            }
            if ($phone !== '' && (isset($seenPhones[$phone]) || $existingPhones->contains($phone))) {
                $duplicateReasons[] = ['field' => 'phone', 'code' => 'duplicate_phone', 'message' => 'An order already exists for this phone number.'];
            }

            if ($externalId !== '') {
                $seenExternal[$externalId] = true;
            }
            if ($phone !== '') {
                $seenPhones[$phone] = true;
            }

            if ($duplicateReasons !== []) {
                $errors = array_merge((array) ($row->errors ?? []), $duplicateReasons);
                $row->errors = $errors;
                if ($row->status === OrderImportRow::STATUS_READY) {
                    $row->status = OrderImportRow::STATUS_DUPLICATE;
                }
                $row->save();
            }
        }
    }

    private function refreshBatchStatus(OrderImportBatch $batch): void
    {
        $totals = $this->totals($batch);
        $status = OrderImportBatch::STATUS_DRAFT;
        if ($totals['total'] > 0 && $totals['created'] === $totals['total']) {
            $status = OrderImportBatch::STATUS_COMPLETED;
        } elseif ($totals['created'] > 0) {
            $status = OrderImportBatch::STATUS_PARTIAL;
        } elseif ($totals['ready'] === $totals['total']) {
            $status = OrderImportBatch::STATUS_READY;
        }
        if ($batch->status !== $status) {
            $batch->update(['status' => $status]);
        }
    }

    private function createOrderForRow(OrderImportBatch $batch, OrderImportRow $row, bool $force): int
    {
        $data = $row->normalized_data ?? [];
        if (empty($row->product_variation_attribute_id) || empty($row->city_id) || empty($data['warehouse_id'])) {
            throw new \RuntimeException('The row is missing a product variant, city, or warehouse.');
        }

        $payload = [
            'account_id' => (int) $batch->account_id,
            'warehouse_id' => (int) $data['warehouse_id'],
            'brand_source_id' => !empty($data['brand_source_id']) ? (int) $data['brand_source_id'] : null,
            // Orders require the same COD payment defaults as the regular quick-order flow.
            'payment_type_id' => 1,
            'payment_method_id' => 1,
            'order_status_id' => 1,
            'carrier_price' => (float) ($data['carrier_price'] ?? 0),
            'city_id' => (int) $row->city_id,
            'discount' => 0,
            'type' => 'sale',
            'sync_google_sheet' => false,
            'force_create' => $force,
            'note' => mb_substr('TikTok import' . (!empty($row->external_id) ? ' · ' . $row->external_id : ''), 0, 255),
            'customer' => [
                'name' => trim((string) ($data['name'] ?? '')),
                'customer_type_id' => 1,
                'phones' => [['title' => (string) $data['phone']]],
                'addresses' => [[
                    'title' => trim((string) ($data['address'] ?? '')),
                    'city_id' => (int) $row->city_id,
                ]],
            ],
            'order_pva' => [[
                'id' => (int) $row->product_variation_attribute_id,
                'quantity' => (int) $row->quantity,
                'price' => (float) $row->price,
            ]],
        ];

        // Keep order creation on the canonical controller path so account codes,
        // customer reuse, addresses and order lines behave like regular orders.
        $response = OrderController::store(new HttpRequest([0 => $payload]), 2);
        $body = $response instanceof \Illuminate\Http\JsonResponse ? $response->getData(true) : [];
        if (($body['statut'] ?? 0) !== 1) {
            $message = $body['data'] ?? 'Order could not be created.';
            if (is_array($message)) {
                $message = implode(' ', array_map('strval', Arr::flatten($message)));
            }
            throw new \RuntimeException((string) $message);
        }

        $id = Arr::first((array) ($body['data'] ?? []));
        if (!$id) {
            throw new \RuntimeException('Order service did not return an order ID.');
        }

        return (int) $id;
    }

    private function findCity(string $label, ?int $accountId = null): ?City
    {
        $trimmed = trim($label);
        if ($trimmed === '') {
            return null;
        }

        if (class_exists(CityAliasResolver::class)) {
            $cityId = CityAliasResolver::resolve($trimmed, $accountId);
            if ($cityId !== null) {
                return City::query()->find($cityId);
            }
        }

        $normalized = mb_strtolower($trimmed);

        return City::query()
            ->whereRaw('LOWER(TRIM(title)) = ?', [$normalized])
            ->first();
    }

    private function findProductByReference(string $reference, int $accountId): ?Product
    {
        $users = AccountUser::query()->where('account_id', $accountId)->pluck('id');
        $term = trim($reference);
        if ($term === '') {
            return null;
        }

        return Product::query()
            ->whereIn('account_user_id', $users)
            ->where('statut', Product::STATUS_ACTIVE)
            ->where(function ($query) use ($term) {
                $query->where('reference', $term)
                    ->orWhere('code', $term)
                    ->orWhere('title', $term);
            })
            ->first();
    }

    private function loadOwnedProduct(int $productId, int $accountId): ?Product
    {
        $users = AccountUser::query()->where('account_id', $accountId)->pluck('id');

        return Product::query()
            ->with(['activePvas.variationAttribute.childVariationAttributes.attribute', 'price'])
            ->whereIn('account_user_id', $users)
            ->where('statut', Product::STATUS_ACTIVE)
            ->whereKey($productId)
            ->first();
    }

    private function resolveVariation(Product $product, array $data): ?ProductVariationAttribute
    {
        $pvas = $product->activePvas;
        if ($pvas->isEmpty()) {
            return null;
        }

        $wanted = collect((array) ($data['attributes'] ?? []))->map(fn ($id) => (int) $id)->filter()->sort()->values()->all();
        $requestedLabels = collect([$data['requested_size'] ?? '', $data['requested_color'] ?? ''])
            ->map(fn ($value) => $this->normalizeLabel((string) $value))
            ->filter()
            ->values();

        foreach ($pvas as $pva) {
            $attributeIds = $pva->variationAttribute?->childVariationAttributes?->pluck('attribute_id')->map(fn ($id) => (int) $id)->sort()->values()->all() ?? [];
            if ($wanted !== [] && $attributeIds === $wanted) {
                return $pva;
            }
            if ($wanted === [] && $requestedLabels->isNotEmpty()) {
                $labels = $pva->variationAttribute?->childVariationAttributes
                    ? $pva->variationAttribute->childVariationAttributes->flatMap(fn ($child) => [$child->attribute?->title, $child->attribute?->code])
                        ->map(fn ($value) => $this->normalizeLabel((string) $value))
                        ->filter()
                        ->values()
                    : collect();
                if ($requestedLabels->every(fn ($value) => $labels->contains($value))) {
                    return $pva;
                }
            }
        }

        if ($wanted === [] && $requestedLabels->isEmpty() && $pvas->count() === 1) {
            return $pvas->first();
        }

        return null;
    }

    private function catalogPrice(Product $product): ?float
    {
        $offerPrice = $product->relationLoaded('price') ? $product->price->first()?->price : $product->price()->first()?->price;
        if ($offerPrice !== null) {
            return (float) $offerPrice;
        }
        $rawPrice = $product->getRawOriginal('sellingprice') ?? $product->getRawOriginal('price');

        return $rawPrice === null ? null : (float) $rawPrice;
    }

    private function variationLabel(ProductVariationAttribute $variation): string
    {
        return $variation->variationAttribute?->childVariationAttributes
            ? $variation->variationAttribute->childVariationAttributes
                ->map(fn ($child) => $child->attribute?->title ?? $child->attribute?->code)
                ->filter()
                ->implode(' · ')
            : '';
    }

    private function normalizeLabel(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function validPhone(string $phone): bool
    {
        return (bool) preg_match('/^0[5-8][0-9]{8}$/', $phone)
            || (bool) preg_match('/^[1-9][0-9]{7,14}$/', $phone);
    }
}
