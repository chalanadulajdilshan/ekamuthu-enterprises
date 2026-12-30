<?php

namespace App\Services\InvoiceVision;

use stdClass;
use UnexpectedValueException;

class InvoiceSchema
{
    public static function definition(bool $documentEvidence = false): array
    {
        $text = ['type' => ['string', 'null']];
        $number = ['type' => ['number', 'null']];
        $integer = ['type' => ['integer', 'null']];
        $array = fn (array $items) => ['type' => 'array', 'items' => $items];
        $object = fn (array $properties) => [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => $properties, 'required' => array_keys($properties),
        ];

        $amount = $documentEvidence ? $text : $number;
        $annotation = $object([
            'kind' => ['type' => 'string', 'enum' => ['handwritten', 'crossed_out', 'proposed_exclusion']],
            'field' => $text,
            'candidate' => $text, 'nearby_field' => $text,
            'association_uncertain' => ['type' => 'boolean'],
            'alternatives' => $array(['type' => 'string']),
            'raw' => ['type' => 'string'],
            'source_page' => ['type' => 'integer'],
        ]);
        return $object([
            ...($documentEvidence ? ['document' => $object([
                'type' => ['type' => 'string', 'enum' => ['supplier_invoice', 'tax_invoice', 'delivery_note',
                    'purchase_return', 'goods_delivery', 'cash_invoice', 'credit_invoice', 'credit_note', 'debit_note', 'purchase_order', 'quotation', 'receipt', 'handwritten_document', 'unknown']],
                'title' => $text,
                'tables' => $array($object([
                    'source_page' => ['type' => 'integer'],
                    'headings' => $array(['type' => 'string']),
                    'row_count' => $integer,
                ])),
                'annotations' => $array($annotation),
                'field_evidence' => $array($object([
                    'field' => ['type' => 'string'], 'row' => $integer,
                    'raw' => $text,
                    'source_page' => $integer,
                    'status' => ['type' => 'string', 'enum' => ['visible', 'uncertain', 'ambiguous', 'unreadable', 'not_present']],
                    'alternatives' => $array(['type' => 'string']),
                    'reason' => $text,
                ])),
            ])] : []),
            'supplier' => $object(array_merge(array_fill_keys(['name', 'code', 'address', 'phone', 'email', 'vat_number', 'tax_id'], $text),
                $documentEvidence ? array_fill_keys(['website', 'registration_number'], $text) : [])),
            'invoice' => $object(array_merge(array_fill_keys(['number', 'date', 'date_raw', 'due_date', 'due_date_raw', 'reference_number',
                'purchase_order_number', 'delivery_note_number', 'currency', 'currency_raw', 'payment_terms'], $text),
                $documentEvidence ? array_fill_keys(['customer_reference', 'sales_order_number', 'delivery_date', 'delivery_date_raw',
                    'sales_representative', 'sales_representative_phone'], $text) : [])),
            'customer' => $object(array_merge(array_fill_keys(['name', 'code', 'address', 'phone', 'email'], $text),
                $documentEvidence ? array_fill_keys(['vat_number'], $text) : [])),
            'items' => $array($object([
                'row_number' => $integer, 'source_page' => ['type' => 'integer'],
                ...array_fill_keys(['product_code', 'barcode', 'description', 'brand', 'unit', 'package_size', 'source_text', 'discount_unclassified'], $text),
                ...array_fill_keys(['quantity', 'unit_price', 'discount_percentage', 'discount_amount',
                    'tax_percentage', 'tax_amount', 'line_total', 'gross_unit_price', 'net_unit_price',
                    'gross_line_total', 'net_line_total'], $amount),
                ...($documentEvidence ? ['annotations' => $array($annotation)] : []),
                'requires_review' => ['type' => 'boolean'],
            ])),
            'financials' => $object([
                ...array_fill_keys(['subtotal', 'discount', 'total_discount', 'line_discounts', 'vat', 'other_tax',
                    'delivery', 'additional_charges', 'rounding', 'grand_total', 'handwritten_total', 'handwritten_discount'], $amount),
                ...($documentEvidence ? array_fill_keys(['total_quantity', 'total_discount_label', 'amount_candidate'], $text) : []),
                ...array_fill_keys(['subtotal_label', 'discount_label', 'grand_total_label'], $text),
            ]),
            'payment' => $object([
                'method' => $text, 'amount_paid' => $amount, 'outstanding_balance' => $amount, 'credit_days' => $integer,
            ]),
            'processed_pages' => $array(['type' => 'integer']),
            'unreadable_pages' => $array(['type' => 'integer']),
            'warnings' => $array(['type' => 'string']),
            'unreadable_fields' => $array(['type' => 'string']),
        ]);
    }

    public static function decode(string $json, int $pages, bool $documentEvidence = false): array
    {
        $decoded = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        if ($documentEvidence) {
            if (! $decoded instanceof stdClass) {
                throw new UnexpectedValueException('Invalid invoice document evidence.');
            }
            // Older saved Astra responses predate table evidence.
            if (($decoded->document ?? null) instanceof stdClass && ! property_exists($decoded->document, 'tables')) {
                $decoded->document->tables = [];
            }
            if (($decoded->financials ?? null) instanceof stdClass) {
                foreach (['total_quantity', 'total_discount_label', 'amount_candidate'] as $key) {
                    if (! property_exists($decoded->financials, $key)) {
                        $decoded->financials->{$key} = null;
                    }
                }
            }
            foreach ([
                'supplier' => ['website', 'registration_number'],
                'customer' => ['vat_number'],
            ] as $section => $fields) {
                if (! isset($decoded->{$section}) || ! $decoded->{$section} instanceof stdClass) {
                    throw new UnexpectedValueException('Invalid invoice '.$section.' evidence.');
                }
                foreach ($fields as $field) {
                    if (! property_exists($decoded->{$section}, $field)) {
                        $decoded->{$section}->{$field} = null;
                    }
                }
            }
            if (! isset($decoded->invoice) || ! $decoded->invoice instanceof stdClass) {
                throw new UnexpectedValueException('Invalid invoice evidence.');
            }
            foreach (['customer_reference', 'sales_order_number', 'delivery_date', 'delivery_date_raw',
                'sales_representative', 'sales_representative_phone'] as $field) {
                if (! property_exists($decoded->invoice, $field)) {
                    $decoded->invoice->{$field} = null;
                }
            }
        }
        foreach (is_array($decoded->items ?? null) ? $decoded->items : [] as $row) {
            if (! $documentEvidence && $row instanceof stdClass && ! property_exists($row, 'discount_unclassified')) {
                $row->discount_unclassified = null;
            }
        }
        $definition = self::definition($documentEvidence);
        $data = self::validate($decoded, $definition);
        if ($data['processed_pages'] !== range(1, $pages)
            || array_diff($data['unreadable_pages'], $data['processed_pages']) || count($data['items']) > 100) {
            throw new UnexpectedValueException('Invoice pages or row count could not be verified.');
        }

        $previousPage = 1;
        $rowReferences = [];
        foreach ($data['items'] as $row) {
            if ($row['source_page'] < $previousPage || $row['source_page'] > $pages) {
                throw new UnexpectedValueException('Invoice row page is invalid.');
            }
            $previousPage = $row['source_page'];
            if ($documentEvidence) {
                $reference = $row['source_page'].':'.$row['row_number'];
                if (($row['row_number'] !== null && ($row['row_number'] <= 0 || isset($rowReferences[$reference])))
                    || $row['source_text'] === null || $row['source_text'] === ''
                    || ($row['quantity'] !== null && (float) $row['quantity'] <= 0)
                    || ($row['quantity'] === null && ! $row['requires_review'])
                    || ($row['discount_percentage'] !== null && ((float) $row['discount_percentage'] < 0 || (float) $row['discount_percentage'] > 100))) {
                    throw new UnexpectedValueException('Invalid or unsupported transaction row evidence.');
                }
                $rowReferences[$reference] = true;
                self::validateEvidencePage($row['annotations'], $pages, $row['source_page']);
                self::validateDecimalFields($row, ['quantity', 'unit_price', 'discount_percentage', 'discount_amount',
                    'tax_percentage', 'tax_amount', 'line_total', 'gross_unit_price', 'net_unit_price', 'gross_line_total', 'net_line_total']);
            }
        }
        if ($documentEvidence) {
            if ($data['invoice']['currency'] !== null && ! preg_match('/^[A-Z]{3}$/D', $data['invoice']['currency'])) {
                throw new UnexpectedValueException('Invalid normalized currency.');
            }
            foreach ($data['document']['tables'] as $table) {
                if ($table['source_page'] < 1 || $table['source_page'] > $pages || $table['row_count'] < 0) {
                    throw new UnexpectedValueException('Invalid product table evidence.');
                }
            }
            self::validateEvidencePage($data['document']['annotations'], $pages);
            foreach ($data['document']['field_evidence'] as $field) {
                $page = $field['source_page'];
                if ($field['field'] === '' || ($page !== null && ($page < 1 || $page > $pages))
                    || ($field['row'] !== null && ($field['row'] < 1 || ($data['items'][$field['row'] - 1]['source_page'] ?? 0) !== $page))
                    || ($field['status'] === 'visible' && ($page === null || $field['raw'] === null || $field['raw'] === ''))) {
                    throw new UnexpectedValueException('Invalid field evidence.');
                }
            }
            self::validateDecimalFields($data['financials'], array_diff(array_keys($data['financials']), ['total_discount_label', 'subtotal_label', 'discount_label', 'grand_total_label']));
            self::validateDecimalFields($data['payment'], ['amount_paid', 'outstanding_balance']);
        }

        foreach (['date', 'due_date'] as $field) {
            $date = $data['invoice'][$field];
            $printed = $data['invoice'][$field.'_raw'];
            if ($date !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
                || ! $printed
                || (preg_match('~^\s*(\d{1,2})[./-](\d{1,2})[./-]\d{2,4}\s*$~D', $printed, $parts)
                    && (int) $parts[1] <= 12 && (int) $parts[2] <= 12 && (int) $parts[1] !== (int) $parts[2]))) {
                $data['invoice'][$field] = null;
                $data['warnings'][] = 'Verify the printed '.str_replace('_', ' ', $field).' manually.';
            }
        }
        if (! in_array($data['payment']['method'], ['cash', 'card', 'bank', 'cheque', 'credit', null], true)) {
            $data['payment']['method'] = null;
        }

        return $data;
    }

    private static function validateDecimalFields(array $record, array $fields): void
    {
        foreach ($fields as $field) {
            if ($record[$field] !== null && ! preg_match('/^-?\d{1,12}(?:\.\d{1,6})?$/D', $record[$field])) {
                throw new UnexpectedValueException('Invalid decimal evidence.');
            }
        }
    }

    private static function validateEvidencePage(array $annotations, int $pages, ?int $rowPage = null): void
    {
        foreach ($annotations as $annotation) {
            $page = $annotation['source_page'];
            if ($annotation['kind'] === 'handwritten' && in_array($annotation['field'], ['quantity', 'quantity_deduction', 'deduction', 'addition', 'purchase_rate', 'selling_price', 'grand_total', 'amount_paid', 'outstanding_balance'], true)) {
                self::validateDecimalFields($annotation, ['candidate']);
            }
            if ($page < 1 || $page > $pages || ($rowPage !== null && $page !== $rowPage) || $annotation['raw'] === '') {
                throw new UnexpectedValueException('Invalid annotation evidence.');
            }
        }
    }

    public static function mergeBatches(array $batches): array
    {
        $merged = $batches[0];
        $merged['batch_conflicts'] = [];
        foreach (['items', 'processed_pages', 'unreadable_pages', 'warnings', 'unreadable_fields'] as $field) {
            $merged[$field] = [];
        }
        $pageOffset = 0;
        foreach ($batches as $batch) {
            foreach ($batch['items'] as $row) {
                $row['source_page'] += $pageOffset;
                $merged['items'][] = $row;
            }
            foreach (['processed_pages', 'unreadable_pages'] as $field) {
                foreach ($batch[$field] as $page) {
                    $merged[$field][] = $page + $pageOffset;
                }
            }
            $nextOffset = $pageOffset + count($batch['processed_pages']);
            foreach (['warnings', 'unreadable_fields'] as $field) {
                foreach ($batch[$field] as $detail) {
                    $merged[$field][] = sprintf('Pages %d–%d: %s', $pageOffset + 1, $nextOffset, $detail);
                }
            }
            $pageOffset = $nextOffset;
        }
        if (count($merged['items']) > 100) {
            throw new UnexpectedValueException('Invoice row limit exceeded across batches.');
        }
        foreach (['supplier', 'invoice', 'customer', 'financials', 'payment'] as $group) {
            foreach (array_keys($merged[$group]) as $field) {
                $values = [];
                foreach ($batches as $batch) {
                    $value = $batch[$group][$field];
                    if ($value !== null && $value !== '') {
                        $values[json_encode($value, JSON_THROW_ON_ERROR)] = $value;
                    }
                }
                $merged[$group][$field] = count($values) === 1 ? reset($values) : null;
                if (count($values) > 1) {
                    $merged['batch_conflicts'][] = $group.'.'.$field;
                    $merged['warnings'][] = 'Conflicting '.str_replace('_', ' ', $group.' '.$field).' across page batches. Verify the invoice.';
                }
            }
        }

        return $merged;
    }

    public static function validate(mixed $value, array $schema): mixed
    {
        $types = (array) $schema['type'];
        if ($value === null && in_array('null', $types, true)) {
            return null;
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            throw new UnexpectedValueException('Invalid evidence category.');
        }
        return match ($types[0]) {
            'object' => self::validateObject($value, $schema['properties']),
            'array' => is_array($value) && count($value) <= 200
                ? array_map(fn ($item) => self::validate($item, $schema['items']), $value) : throw new UnexpectedValueException(),
            'string' => is_string($value) && mb_strlen($value) <= 2000 ? trim($value) : throw new UnexpectedValueException(),
            'integer' => is_int($value) && abs($value) <= 1000000 ? $value : throw new UnexpectedValueException(),
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) <= 999999999999
                ? $value : throw new UnexpectedValueException(),
            'boolean' => is_bool($value) ? $value : throw new UnexpectedValueException(),
        };
    }

    private static function validateObject(mixed $value, array $properties): array
    {
        if (! $value instanceof stdClass || count(get_object_vars($value)) !== count($properties)) {
            throw new UnexpectedValueException();
        }
        $result = [];
        foreach ($properties as $key => $schema) {
            if (! property_exists($value, $key)) {
                throw new UnexpectedValueException();
            }
            $result[$key] = self::validate($value->{$key}, $schema);
        }

        return $result;
    }
}
