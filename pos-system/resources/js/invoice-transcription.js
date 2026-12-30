import { invoiceDiscountColumn } from './invoice-semantics.js';

const COLUMN_ROLES = new Map([
    ['code', 'code'], ['item code', 'code'], ['product code', 'code'], ['barcode', 'barcode'],
    ['description', 'description'], ['item description', 'description'], ['product description', 'description'],
    ['qty', 'quantity'], ['quantity', 'quantity'], ['unit', 'unit'], ['uom', 'unit'], ['pack size', 'packageSize'],
    ['unit price', 'unitPrice'], ['gross unit price', 'grossUnit'], ['gross unit', 'grossUnit'],
    ['net unit price', 'netUnit'], ['net unit', 'netUnit'],
    ['gross line total', 'grossLine'], ['gross line', 'grossLine'], ['gross amount', 'grossLine'],
    ['discount %', 'discountPercent'], ['disc %', 'discountPercent'], ['discount percentage', 'discountPercent'],
    ['discount amt', 'discountAmount'], ['discount amount', 'discountAmount'], ['disc amt', 'discountAmount'],
    ['tax amount', 'lineTax'], ['vat amount', 'lineTax'],
    ['line total', 'lineTotal'], ['net line total', 'netLine'], ['net amount', 'netLine'], ['net line', 'netLine'],
]);
const SUMMARY_ROLES = new Map([
    ['subtotal', 'subtotal'], ['sub total', 'subtotal'], ['subtotal before discounts', 'subtotal'],
    ['subtotal before line discounts', 'subtotal'],
    ['invoice level discount', 'headerDiscount'], ['invoice discount', 'headerDiscount'],
    ['total line discount', 'lineDiscount'], ['total line discounts', 'lineDiscount'],
    ['vat', 'tax'], ['tax', 'tax'], ['total tax', 'tax'],
    ['additional charges', 'charges'], ['grand total', 'grandTotal'], ['invoice total', 'grandTotal'],
]);
const TEXT_FIELDS = new Set(['code', 'barcode', 'description', 'unit', 'packageSize']);

function headingKey(raw) {
    return String(raw ?? '').toLowerCase().replace(/[-_.:/]/g, ' ').replace(/\s+/g, ' ').replace(/\s*%/g, ' %').trim();
}

export function printedDecimal(raw, role) {
    if (raw == null) return null;
    let text = String(raw).trim();
    if (role === 'discountPercent') text = text.replace(/%$/, '').trim();
    else text = text.replace(/^(?:lkr|rs\.?)\s*/i, '').trim();
    if (!/^-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?$/.test(text)) return null;
    return text.replace(/,/g, '');
}

function fixed(value, precision) {
    if (value == null) return null;
    if (!/^-?\d+(?:\.\d+)?$/.test(value)) return null;
    const [integer, fraction = ''] = value.replace(/^-/, '').split('.');
    const parts = fraction.padEnd(precision + 1, '0');
    const units = BigInt(integer) * 10n ** BigInt(precision)
        + BigInt(parts.slice(0, precision) || '0') + (parts[precision] >= '5' ? 1n : 0n);
    return value.startsWith('-') ? -units : units;
}

function roundQuotient(numerator, denominator) {
    return numerator < 0n ? -roundQuotient(-numerator, denominator) : (numerator + denominator / 2n) / denominator;
}

function money(cents) {
    const absolute = cents < 0n ? -cents : cents;
    return `${cents < 0n ? '-' : ''}${absolute / 100n}.${String(absolute % 100n).padStart(2, '0')}`;
}

function checkLine(fields, index) {
    const notices = [];
    const qty = fixed(fields.quantity?.value, 3);
    const grossUnit = fixed(fields.grossUnit?.value, 2);
    const netUnit = fixed(fields.netUnit?.value, 2);
    const gross = fixed(fields.grossLine?.value, 2);
    const net = fixed(fields.netLine?.value, 2);
    const percent = fixed(fields.discountPercent?.value, 4);
    const discount = fixed(fields.discountAmount?.value, 2);
    const tax = fixed(fields.lineTax?.value, 2);
    const genericUnit = fixed(fields.unitPrice?.value, 2);
    const genericLine = fixed(fields.lineTotal?.value, 2);
    const compare = (label, printed, calculated) => {
        if (printed !== null && calculated !== null && printed !== calculated) {
            notices.push(`Row ${index + 1} ${label}: printed ${money(printed)}, calculated ${money(calculated)}.`);
        }
    };
    if (qty !== null && qty > 0n && grossUnit !== null) {
        compare('gross line total', gross, roundQuotient(qty * grossUnit, 1000n));
    }
    if (qty !== null && qty > 0n && netUnit !== null && (tax === null || tax === 0n)) {
        compare('net line total before tax', net, roundQuotient(qty * netUnit, 1000n));
    }
    if (gross !== null && percent !== null) {
        compare('discount amount', discount, roundQuotient(gross * percent, 1000000n));
    }
    if (grossUnit !== null && percent !== null && percent >= 0n && percent <= 1000000n) {
        compare('net unit after percentage discount', netUnit, roundQuotient(grossUnit * (1000000n - percent), 1000000n));
    }
    if (qty !== null && qty > 0n && percent !== null && percent >= 0n && percent <= 1000000n
        && (grossUnit ?? genericUnit) !== null && (net ?? genericLine) !== null && (tax ?? 0n) === 0n) {
        const grossCandidate = roundQuotient(qty * (grossUnit ?? genericUnit), 1000n);
        const afterDiscount = grossCandidate - roundQuotient(grossCandidate * percent, 1000000n);
        if (afterDiscount !== (net ?? genericLine)) {
            notices.push(`Row ${index + 1} would total ${money(afterDiscount)} after the printed percentage if the unit price is gross and there are no other line adjustments. The captured line total is ${money(net ?? genericLine)}.`);
        }
    }
    if (gross !== null && discount !== null && tax !== null) {
        compare('net line total with tax', net, gross - discount + tax);
    }
    if (qty !== null && qty !== 1000n && genericUnit !== null && genericUnit === genericLine) {
        notices.push(`Row ${index + 1} shows identical unit price and line total despite quantity ${fields.quantity.value}. Verify column positions and price basis.`);
    }
    return notices;
}

export function interpretInvoiceTranscription(transcription) {
    const discountRoles = { discountPercentage: 'discountPercent', discount: 'discountAmount', discountUnclassified: 'discountUnclassified' };
    const roles = transcription.headings.map((heading) =>
        discountRoles[invoiceDiscountColumn(heading)] || COLUMN_ROLES.get(headingKey(heading)));
    const warnings = [...transcription.warnings];
    const duplicateRoles = new Set(roles.filter((role, column) => role && roles.indexOf(role) !== column));
    duplicateRoles.forEach((role) => warnings.push(`Multiple headings for ${role}; verify their meaning in the original.`));
    const table = transcription.rows.map((row, index) => {
        const fields = {};
        row.forEach((raw, column) => {
            const role = roles[column] === 'discountUnclassified' && /%\s*$/.test(raw) && !roles.includes('discountPercent')
                ? 'discountPercent' : roles[column];
            if (!role || duplicateRoles.has(role) || raw == null || !String(raw).trim()) return;
            const value = TEXT_FIELDS.has(role) ? raw.trim() : printedDecimal(raw, role);
            if (value !== null) fields[role] = { value, raw, row: index + 1, column: column + 1, heading: transcription.headings[column] };
        });
        warnings.push(...checkLine(fields, index));
        return fields;
    });
    const summary = {};
    const conflicted = new Set();
    transcription.summary.forEach(({ label, amount, handwritten }, index) => {
        if (handwritten) return;
        const role = SUMMARY_ROLES.get(headingKey(label));
        const value = printedDecimal(amount, role);
        if (!role || value === null || conflicted.has(role)) return;
        if (summary[role] && fixed(summary[role].value, 2) !== fixed(value, 2)) {
            delete summary[role];
            conflicted.add(role);
            warnings.push(`Conflicting printed ${role} amounts. Verify both entries against the original.`);
        } else if (!summary[role]) summary[role] = { value, raw: amount, label, entry: index + 1 };
    });
    const total = fixed(summary.grandTotal?.value, 2);
    const lineAmounts = table.map((row) => fixed((row.netLine ?? row.lineTotal)?.value, 2));
    if (total !== null && lineAmounts.length > 0 && lineAmounts.every((amount) => amount !== null)) {
        const sum = lineAmounts.reduce((acc, amount) => acc + amount, 0n);
        if (sum !== total) warnings.push(`Captured line totals sum to ${money(sum)}. Difference from the printed grand total: ${money(sum - total)}. Verify price basis and invoice adjustments.`);
    }
    const totals = ['subtotal', 'headerDiscount', 'lineDiscount', 'tax', 'charges', 'grandTotal'].map((key) => fixed(summary[key]?.value, 2));
    if (totals.every((value) => value !== null)) {
        const [subtotal, headerDiscount, lineDiscount, tax, charges, grand] = totals;
        const candidate = subtotal - headerDiscount - lineDiscount + tax + charges;
        if (candidate !== grand) warnings.push(`If the subtotal is gross and tax is added, the printed summaries imply ${money(candidate)}. The printed grand total is ${money(grand)}.`);
    }
    return { table, summary, warnings: [...new Set(warnings)] };
}
