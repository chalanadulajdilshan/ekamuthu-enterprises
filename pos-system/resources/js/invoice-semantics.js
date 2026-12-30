const AMBIGUOUS_RUPEES = /^(?:rs\.?|rupees?|₨)$/iu;
const RUPEES_AND_CENTS = /^(?:rs\.?\s*cts\.?|rupees?\s*(?:and\s*)?cents?)$/iu;
const SRI_LANKAN_RUPEES = /^(?:lkr|sl\s*rs\.?|sri lankan rupees?|රු(?:පියල්)?\.?|இலங்கை ரூபாய்)$/iu;
const UNIT_GROUPS = [
    ['pack', 'pkt', 'pkts', 'packs', 'packet', 'packets'],
    ['pcs', 'pc', 'pce', 'nos', 'no', 'piece', 'pieces', 'number', 'numbers'],
    ['box', 'boxes', 'bx'],
    ['bag', 'bags'],
    ['ctn', 'carton', 'cartons'], ['set', 'sets'], ['ft', 'feet', 'foot'],
    ['g', 'gm', 'gram', 'grams'], ['ml', 'millilitre', 'millilitres'],
    ['kg', 'kgs', 'kilogram', 'kilograms'],
    ['m', 'mtr', 'mtrs', 'meter', 'meters', 'metre', 'metres'],
    ['l', 'ltr', 'ltrs', 'litre', 'litres', 'liter', 'liters'],
    ['can', 'cans'],
    ['tin', 'tins'],
    ['length', 'lengths'],
    ['roll', 'rolls'],
    ['bundle', 'bundles'],
    ['dozen', 'doz', 'dozens', 'dos'],
    ['pair', 'pr', 'prs', 'pairs'],
];
const UNIT_ALIASES = new Map(UNIT_GROUPS.flatMap((group) => group.map((alias) => [alias, group[0]])));

const DOCUMENT_TITLES = new Map([
    ['purchase invoice', 'supplier_invoice'], ['warehouse invoice', 'supplier_invoice'],
    ['sales invoice', 'supplier_invoice'], ['supply invoice', 'supplier_invoice'],
    ['invoice', 'supplier_invoice'], ['supplier invoice', 'supplier_invoice'], ['commercial invoice', 'supplier_invoice'],
    ['tax invoice', 'tax_invoice'], ['cash invoice', 'cash_invoice'], ['credit invoice', 'credit_invoice'],
    ['purchase return', 'purchase_return'], ['goods delivery', 'goods_delivery'], ['goods delivery note', 'goods_delivery'],
    ['delivery note', 'delivery_note'], ['delivery order', 'delivery_note'],
    ['credit note', 'credit_note'], ['debit note', 'debit_note'], ['purchase order', 'purchase_order'],
    ['quotation', 'quotation'], ['pro forma invoice', 'quotation'], ['receipt', 'receipt'],
]);

export function classifyInvoiceHeading(lines) {
    const headings = lines.slice(0, 6);
    const disclaimer = headings.find((line) => /\bnot\s+(?:a|an)\s+(?:tax\s+)?invoice\b/i.test(line));
    if (disclaimer) return { type: 'unknown', title: disclaimer };
    const matches = headings.flatMap((title) => {
        const type = DOCUMENT_TITLES.get(title.toLowerCase().trim());
        return type ? [{ type, title }] : [];
    });
    return matches.find((document) => supplierDocumentHold(document)) ?? matches[0] ?? null;
}

export function supplierDocumentHold(document) {
    if (!document) return null;
    if (!['supplier_invoice', 'tax_invoice', 'cash_invoice', 'credit_invoice'].includes(document.type)) {
        return `Document type requires separate review (${document.type.replaceAll('_', ' ')}). This document cannot transfer as a supplier invoice.`;
    }
    return null;
}

export const DISCOUNT_HEADING = /(?:%\s*)?\b(?:discount|disc|dis)\b\.?(?:\s*\(?(?:%|percent(?:age)?\b|pct\b|rate\b|amount\b|amt\b|value\b|lkr\b|rs\.?\b)\)?)?/gi;

export function invoiceDiscountColumn(heading) {
    const text = String(heading ?? '').replace(/[()[\]]/g, ' ').trim().replace(/\s+/g, ' ');
    if (!/^(?:%\s*)?(?:(?:item|line) )?(?:discount|disc|dis)\.?(?:\s*[%a-z.]+)?$/i.test(text)) return null;
    if (/(?:%|\b(?:percent(?:age)?|pct|rate)\b)/i.test(text)) return 'discountPercentage';
    if (/\b(?:amount|amt|value|lkr|rs)\b/i.test(text)) return 'discount';
    return /^(?:(?:item|line) )?(?:discount|disc|dis)\.?$/i.test(text) ? 'discountUnclassified' : null;
}

export function normalizeInvoiceCurrency({ raw, code, baseCurrency, supplierAddress, supplierPhone, customerAddress }) {
    const printed = String(raw || code || '').normalize('NFC').trim().replace(/\s+/g, ' ');
    const normalizedCode = String(code || '').trim().toUpperCase();
    const printedCode = /^[A-Z]{3}$/i.test(printed) ? printed.toUpperCase() : '';
    const conflictingCodes = normalizedCode && printedCode && normalizedCode !== printedCode;
    const conflictingForeignCode = /^[A-Z]{3}$/.test(normalizedCode) && normalizedCode !== 'LKR';
    const configuredLkr = String(baseCurrency || '').trim().toUpperCase() === 'LKR';
    const localRupees = RUPEES_AND_CENTS.test(printed) || AMBIGUOUS_RUPEES.test(printed);
    if (conflictingCodes || (localRupees && conflictingForeignCode)) {
        return { code: '', raw: printed };
    }
    if (localRupees && configuredLkr) {
        return { code: 'LKR', raw: printed };
    }
    if (RUPEES_AND_CENTS.test(printed)) {
        const sriLankanSupplier = /\b(?:sri lanka|colombo|keselwatta)\b/i.test(supplierAddress || '')
            || /^\+94[\s\d().-]+$/.test(supplierPhone || '');
        const localCustomer = /\b(?:sri lanka|colombo|dehiwala|kandy|galle|jaffna)\b/i.test(customerAddress || '');
        return { code: '', ...((!normalizedCode || normalizedCode === 'LKR') && (sriLankanSupplier || localCustomer) ? { suggestedCode: 'LKR' } : {}), raw: printed };
    }
    if (SRI_LANKAN_RUPEES.test(printed)) return { code: 'LKR', raw: printed };
    if (!AMBIGUOUS_RUPEES.test(printed)) return { code: printed.toUpperCase(), raw: printed };
    const sriLankanSupplier = /\b(?:sri lanka|colombo)\b/i.test(supplierAddress || '')
        || /^\+94[\s\d().-]+$/.test(supplierPhone || '');
    return {
        code: '',
        ...(!conflictingForeignCode && sriLankanSupplier ? { suggestedCode: 'LKR' } : {}),
        raw: printed,
    };
}

export function normalizeInvoiceUnit(value) {
    const key = String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '');
    return UNIT_ALIASES.get(key) || key;
}

export function resolveInvoiceUnit(line, product) {
    const choices = [{ id: '', name: product?.unit, factor: 1 }, ...(product?.units || [])];
    if (!product || !normalizeInvoiceUnit(line.unit)) return null;
    const candidates = choices.filter((unit) => normalizeInvoiceUnit(unit.name) === normalizeInvoiceUnit(line.unit));
    if (line.packageSize) {
        const count = String(line.packageSize).match(/^\s*(?:(?:pack|packet|box|bag|ctn|carton) of\s+)?(\d+)\s*(?:pieces?|pcs?\.?|nos?\.?)?\s*(?:(?:per\s+|\/)(?:pack|packet|box|bag|ctn|carton))?\s*$/i);
        const packageUnit = ['pack', 'box', 'bag', 'ctn'].includes(normalizeInvoiceUnit(line.unit));
        // A weight printed on a bag describes its contents, not a conversion to pieces.
        if (packageUnit && candidates.length === 1 && candidates[0].id === ''
            && /^\s*\d+(?:\.\d+)?\s*(?:kg|g|ml|l)\s*$/i.test(line.packageSize)) return '';
        if (!count && packageUnit) return null;
        if (count && Number(count[1]) > 1) {
            if (!packageUnit || normalizeInvoiceUnit(product.unit) !== 'pcs') return null;
            const matchingFactors = candidates.filter((unit) => Number(unit.factor) === Number(count[1]));
            return matchingFactors.length === 1 ? String(matchingFactors[0].id) : null;
        }
    }
    return candidates.length === 1 ? String(candidates[0].id) : null;
}

export function verifiedPurchaseRateForUnit(product, selectedUnitId = '') {
    const units = product?.units || [];
    const selectedUnit = selectedUnitId
        ? units.find((unit) => String(unit.id) === String(selectedUnitId))
        : null;
    if (selectedUnitId && !selectedUnit) return null;

    const selectedFactor = selectedUnit ? Number(selectedUnit.factor) : 1;
    if (!Number.isFinite(selectedFactor) || selectedFactor <= 0) return null;

    const purchaseOrderItem = product?.po_item;
    const orderCost = Number(purchaseOrderItem?.unit_cost);
    const orderFactor = Number(purchaseOrderItem?.unit_factor);
    if (purchaseOrderItem?.unit_cost !== null && purchaseOrderItem?.unit_cost !== undefined
        && purchaseOrderItem?.unit_factor !== null && purchaseOrderItem?.unit_factor !== undefined
        && Number.isFinite(orderCost) && orderCost >= 0 && Number.isFinite(orderFactor) && orderFactor > 0) {
        return Math.round((orderCost / orderFactor * selectedFactor) * 100) / 100;
    }

    const baseCost = Number(product?.last_cost);
    if (product?.last_cost !== null && product?.last_cost !== undefined && product?.last_cost !== ''
        && Number.isFinite(baseCost) && baseCost >= 0) {
        return Math.round(baseCost * selectedFactor * 100) / 100;
    }

    return null;
}
