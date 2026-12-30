<?php

namespace App\Services\InvoiceVision;

use UnexpectedValueException;

final class IndependentReading
{
    public const FIELDS = ['product_code', 'quantity', 'purchase_rate', 'selling_price', 'internal_product_code',
        'unit', 'crossed_out_row', 'financial_footer', 'discount', 'line_amount', 'grand_total', 'subtotal',
        'invoice_number', 'invoice_date', 'delivery_date', 'supplier', 'supplier_phone', 'sales_representative',
        'customer_reference', 'annotation', 'other'];

    public static function definition(): array
    {
        $text = ['type' => ['string', 'null']];
        $properties = [
            'raw' => $text,
            'value' => $text,
            'origin' => ['type' => 'string', 'enum' => ['printed', 'handwritten', 'unknown']],
            'alternatives' => ['type' => 'array', 'items' => ['type' => 'string']],
            'status' => ['type' => 'string', 'enum' => ['visible', 'uncertain', 'ambiguous', 'unreadable', 'not_present']],
            'sufficient_context' => ['type' => 'boolean'],
            'human_review_required' => ['type' => 'boolean'],
        ];
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public static function decode(string $json, string $field): array
    {
        $value = InvoiceSchema::validate(json_decode($json, false, 16, JSON_THROW_ON_ERROR), self::definition());
        if (count($value['alternatives']) > 8 || ($value['status'] === 'visible'
            && (! $value['sufficient_context'] || $value['raw'] === null || $value['raw'] === ''
                || $value['value'] === null || $value['value'] === ''))
            || (in_array($value['status'], ['unreadable', 'not_present'], true)
                && $value['value'] !== null)) {
            throw new UnexpectedValueException('Invalid independent reading.');
        }
        $value['human_review_required'] = $value['human_review_required'] || $value['status'] !== 'visible'
            || ! $value['sufficient_context'] || $value['alternatives'] !== [];
        return ['field' => $field, ...$value];
    }
}
