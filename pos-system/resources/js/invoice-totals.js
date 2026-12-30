const ROUNDING_TOLERANCE_CENTS = 1n;

function parseCents(value) {
    if (value === null || value === undefined || String(value).trim() === '') {
        return { cents: null, invalid: false };
    }

    const match = String(value).trim().match(/^\+?(\d+)(?:\.(\d+))?$/);
    if (!match) return { cents: null, invalid: true };

    const fraction = match[2] || '';
    let cents = BigInt(match[1]) * 100n + BigInt((fraction + '00').slice(0, 2));
    if (Number(fraction[2] || 0) >= 5) cents += 1n;
    return { cents, invalid: false };
}

function formatCents(cents) {
    if (cents === null || cents === undefined) return null;
    const magnitude = cents < 0n ? -cents : cents;
    const fraction = String(magnitude % 100n).padStart(2, '0');
    return `${cents < 0n ? '-' : ''}${magnitude / 100n}.${fraction}`;
}

export function sumPrintedAmounts(...amounts) {
    const present = amounts.filter((amount) => amount !== null && amount !== undefined);
    if (!present.length) return null;
    const cents = present.map((amount) => {
        const value = String(amount).trim();
        const parsed = parseCents(value.replace(/^-/, '')).cents;
        return parsed === null ? null : value.startsWith('-') ? -parsed : parsed;
    });
    const total = sumCents(cents);
    return total === null ? null : Number(formatCents(total));
}

export function zeroVarianceLineDiscrepancyNote(overallDifference, hasUnresolvedLineAmounts) {
    if (!hasUnresolvedLineAmounts || overallDifference === null || overallDifference === undefined
        || String(overallDifference).trim() === '') return '';
    const difference = Number(overallDifference);
    return Number.isFinite(difference) && Math.abs(difference) <= 0.01
        ? ' (overall variance is zero; line discrepancy remains unresolved)' : '';
}

function invalidPercentage(row) {
    const raw = row.discountPercentage ?? row.discount_percentage;
    return raw != null && (decimalUnits(raw, 4) === null || Number(raw) > 100);
}

function unresolvedDiscount(row) {
    return invalidPercentage(row) || (row.verifyDiscount && row.discount == null && row.discountPercentage == null);
}

// Keep the OCR evidence independent of editable amounts and product matching.
export function quarantineLocalAmounts(invoice) {
    const missingHeader = !invoice.invoiceNumber && !invoice.invoiceDate && invoice.totals.grandTotal == null;
    const audit = inspectInvoiceFinancialFields({ items: invoice.items });
    const flagged = new Set(audit.issues.map(issue => issue.index));
    const fields = ['quantity','unitPrice','grossUnitPrice','netUnitPrice','discount','discountPercentage',
        'tax','grossLineTotal','netLineTotal','lineTotal','calculatedLineTotal','calculatedDiscountAmount','calculatedDiscountPercentage'];
    const items = invoice.items.map((row, index) => {
        const invalid = invalidPercentage(row);
        const invalidInputs = !(decimalUnits(row.quantity, 3) > 0n)
            || decimalUnits(row.grossUnitPrice ?? row.unitPrice ?? row.netUnitPrice, 4) === null;
        if (!invalid && !invalidInputs && !missingHeader && !flagged.has(index)) return row;
        const copy = { ...row, needsReview: true, unverifiedOcr: true,
            verifyDiscount: invalid || row.discount != null || row.discountPercentage != null,
            originalValues: { ...row.originalValues } };
        for (const key of fields) {
            if (row[key] != null) copy.originalValues[key] = row[key];
            copy[key] = null;
        }
        return copy;
    });
    if (!items.some(row => row.unverifiedOcr) && !missingHeader) return invoice;
    const totals = { ...invoice.totals };
    for (const field of ['subtotal','grandTotal','discount','lineDiscountSummary','tax','additionalCharges','amountPaid','outstandingBalance']) {
        if (missingHeader || parseCents(totals[field]).invalid) totals[field] = null;
    }
    return { ...invoice, items, totals, originalRows: structuredClone(invoice.items),
        originalTotals: structuredClone(invoice.totals), unverifiedOcr: true,
        extractionMethod: 'Unverified local OCR',
        warnings: ['Unverified local OCR. Unreliable amounts were removed from calculations. Check the raw text and re-enter quantities, rates, discounts and totals from the document.', ...invoice.warnings] };
}

export function deriveEffectiveLineAmounts(items) {
    let grossCents = 0n;
    let netCents = 0n;
    let discountCents = 0n;
    let complete = true;
    const lines = items.map((row) => {
        const quantity = decimalUnits(row.quantity, 3);
        const grossRate = decimalUnits(row.grossUnitPrice ?? row.gross_unit_price ?? row.unitPrice ?? row.unit_price ?? row.grossUnitPrice, 4);
        const gross = grossRate !== null && quantity > 0n
            ? roundRatio(quantity * grossRate, 100000n)
            : parseCents(row.grossLineTotal ?? row.gross_line_total).cents;
        const net = parseCents(row.netLineTotal ?? row.net_line_total ?? row.lineTotal ?? row.line_total).cents;
        if (unresolvedDiscount(row) || gross === null || net === null || net < 0n || net > gross) {
            complete = false;
            return { gross: null, net: null, discount: null, effectivePercentage: null };
        }
        const discount = gross - net;
        const percentage = gross > 0n
            ? formatCents(roundRatio(discount * 10000n, gross) * 1n)
            : null;
        grossCents += gross;
        netCents += net;
        discountCents += discount;
        return {
            gross: formatCents(gross),
            net: formatCents(net),
            discount: formatCents(discount),
            effectivePercentage: percentage,
        };
    });
    return {
        complete,
        grossSubtotal: complete ? formatCents(grossCents) : null,
        netSubtotal: complete ? formatCents(netCents) : null,
        effectiveLineDiscount: complete ? formatCents(discountCents) : null,
        lines,
    };
}

// Quantity is in thousandths, rates in ten-thousandths and percentages in 0.0001%.
function percentageNet(quantity, rate, gross, percent) {
    if (percent === null || percent > 1000000n || gross === null) return null;
    const keep = 1000000n - percent;
    return rate !== null && quantity > 0n
        ? roundRatio(quantity * rate * keep, 100000000000n)
        : roundRatio(gross * keep, 1000000n);
}

function formatRate(rate) {
    return formatCents(rate / 100n) + String(rate % 100n).padStart(2, '0').replace(/0+$/, '');
}

export function supportsNativeArnCost({ supported, unitCost }) {
    return supported && /^\d+(?:\.\d{1,2})?$/.test(unitCost);
}

export function calculateNetPurchaseUnitCost(row) {
    const quantity = decimalUnits(row.quantity, 3);
    const rate = decimalUnits(row.grossUnitPrice ?? row.gross_unit_price ?? row.unitPrice
        ?? row.unit_price ?? row.fallbackGrossUnitPrice, 4);
    const printed = parseCents(row.netLineTotal ?? row.net_line_total ?? row.lineTotal ?? row.line_total);
    const explicitRate = decimalUnits(row.netUnitPrice ?? row.net_unit_price, 4);
    const discount = parseCents(row.discount ?? row.discountAmount ?? row.discount_amount);
    const percent = decimalUnits(row.discountPercentage ?? row.discount_percentage, 4);
    const invalid = { supported: false, unitCost: null, netLineTotal: null };
    if (!quantity || printed.invalid || discount.invalid || unresolvedDiscount(row)) return invalid;
    if (rate === null && (explicitRate === null || discount.cents || percent)) return invalid;
    const gross = roundRatio(quantity * (rate ?? explicitRate), 100000n);
    const net = percentageNet(quantity, rate, gross, percent) ?? gross - (discount.cents ?? 0n);
    if (net < 0n || (discount.cents !== null && gross - net !== discount.cents)) return invalid;
    const unit = explicitRate ?? (percent !== null && rate !== null
        ? roundRatio(rate * (1000000n - percent), 1000000n)
        : !discount.cents ? rate : roundRatio(net * 100000n, quantity));
    if (roundRatio(quantity * unit, 100000n) !== net || (printed.cents !== null && printed.cents !== net)) {
        return { ...invalid, netLineTotal: formatCents(net) };
    }
    return {
        supported: true, unitCost: formatRate(unit), netLineTotal: formatCents(net),
        grossLineTotal: rate === null ? null : formatCents(gross), discountAmount: formatCents(gross - net),
    };
}

export function inspectPrintedLineTotals({ rows, subtotal, discount, grandTotal, tax, charges, rowAmounts = [] }) {
    const messages = [];
    let blocks = false;
    const lineSum = sumCents(rows.map((value) => parseCents(value).cents));
    const disc = parseCents(discount).cents;
    const grand = parseCents(grandTotal).cents;
    const grossLineSum = sumCents(rowAmounts.map((row) => {
        const quantity = decimalUnits(row.quantity, 3);
        const rate = decimalUnits(row.grossPrice ?? row.price, 4);
        return quantity !== null && quantity > 0n && rate !== null ? roundRatio(quantity * rate, 100000n) : null;
    }));
    if (disc > 0n && grossLineSum !== null && disc >= grossLineSum) {
        messages.push('Check the reported discount: it equals or exceeds the calculated gross line amounts.');
    }
    rowAmounts.forEach((row, index) => {
        const amount = parseCents(row.total).cents;
        const price = decimalUnits(row.price, 4);
        const quantity = decimalUnits(row.quantity, 3);
        if (!(quantity > 0n) || price === null || amount === null
            || [row.discount, row.tax].some((value) => parseCents(value).cents > 0n)) return;
        const extended = roundRatio(quantity * price, 100000n);
        if (withinRoundingTolerance(extended, amount)) return;
        messages.push(`Line ${index + 1}: quantity × unit price gives ${formatCents(extended)}, compared with the entered line total ${formatCents(amount)}. Verify the price column and any discounts or tax.`);
        blocks = true;
    });
    if (lineSum === null || grand === null) return { messages, blocks };
    const difference = lineSum - grand;
    if (withinRoundingTolerance(lineSum, grand)) return { messages, blocks };
    const verifiedNoAdjustments = [discount, tax, charges].every((value) => parseCents(value).cents === 0n);
    messages.push(`Printed line totals sum to ${formatCents(lineSum)}. Line totals minus grand total: ${formatCents(difference)}. Verify gross and net values and any invoice adjustments.`);
    return { messages, blocks: blocks || verifiedNoAdjustments };
}

function sumCents(values) {
    if (!values.length) return null;
    let total = 0n;
    for (const value of values) {
        if (value === null) return null;
        total += value;
    }
    return total;
}

function withinRoundingTolerance(left, right) {
    return left !== null && right !== null && (left >= right ? left - right : right - left) <= ROUNDING_TOLERANCE_CENTS;
}

export function sumInvoiceQuantities(values) {
    if (!values.length) return null;
    const units = values.map((value) => decimalUnits(value, 6));
    if (units.some((value) => value === null)) return null;
    const sum = units.reduce((a, b) => a + b, 0n);
    return String(sum / 1000000n) + (sum % 1000000n
        ? '.' + String(sum % 1000000n).padStart(6, '0').replace(/0+$/, '') : '');
}

function decimalUnits(value, precision) {
    const match = String(value ?? '').trim().match(/^\+?(\d+)(?:\.(\d+))?$/);
    if (!match) return null;
    const fraction = (match[2] || '').padEnd(precision + 1, '0');
    return BigInt(match[1]) * 10n ** BigInt(precision) + BigInt(fraction.slice(0, precision))
        + (fraction[precision] >= '5' ? 1n : 0n);
}

const roundRatio = (numerator, denominator) => (numerator + denominator / 2n) / denominator;

export function inspectInvoiceFinancialFields({
    items, subtotal, subtotalBasis, lineDiscountSummary, grandTotal, taxTreatment,
}) {
    const issues = [];
    const calculatedLines = [];
    const add = (index, field, current, expected, reason) => issues.push({
        index, field, current: current ?? '', expected, reason,
    });
    const compare = (index, field, current, expected, reason) => {
        const cents = parseCents(current).cents;
        const exact = field === 'invoiceLineDiscountSummary' || (index !== null && items[index].discountPercentage != null);
        if (cents !== null && expected !== null && (exact ? cents !== expected : !withinRoundingTolerance(cents, expected))) {
            add(index, field, current, formatCents(expected), reason);
        }
    };
    items.forEach((row, index) => {
        const quantity = decimalUnits(row.quantity, 3);
        if (unresolvedDiscount(row)) {
            add(index, 'discountPercentage', row.discountPercentage, null,
                'Verify the printed discount. Enter a percentage from 0 to 100 or the verified amount.');
            calculatedLines.push({ gross: null, discount: null, expectedDiscount: null, expectedNet: null,
                printedNet: formatCents(parseCents(row.netLineTotal ?? row.lineTotal).cents),
                effectiveDiscount: null, effectivePercentage: null, net: null, canCompareGenericSubtotal: false });
            return;
        }
        const explicitGross = row.grossUnitPrice != null || row.grossLineTotal != null;
        const explicitNet = row.netUnitPrice != null || row.netLineTotal != null;
        const hasDiscount = [row.discount, row.discountPercentage, row.discountUnclassified].some((value) => Number(value) !== 0 && value != null);
        const rate = decimalUnits(row.grossUnitPrice ?? (explicitNet ? null : row.unitPrice), 4);
        // The printed rate applies to the printed purchase unit. Stock pack conversion is separate.
        const extended = quantity > 0n && rate !== null ? roundRatio(quantity * rate, 100000n) : null;
        const gross = extended ?? parseCents(row.grossLineTotal).cents;
        const netField = row.netLineTotal != null ? 'netLineTotal' : 'lineTotal';
        const net = parseCents(row[netField]).cents;
        const discount = parseCents(row.discount).cents;
        const percent = decimalUnits(row.discountPercentage, 4);
        const tax = parseCents(row.tax).cents;
        const taxUnknown = row.taxPercentage > 0 && tax === null;
        const discountBasis = explicitGross || (!explicitNet && hasDiscount);
        const netRate = decimalUnits(row.netUnitPrice, 4);
        const extendedNet = quantity > 0n && netRate !== null ? roundRatio(quantity * netRate, 100000n) : null;
        let lineTax = null;
        if (!taxUnknown && (tax === null || tax === 0n)) lineTax = 0n;
        else if (!taxUnknown && tax > 0n) {
            if (netField === 'lineTotal' && taxTreatment === 'exclusive') lineTax = tax;
            else if (extendedNet !== null && withinRoundingTolerance(net, extendedNet)) lineTax = 0n;
            else if (extendedNet !== null && withinRoundingTolerance(net, extendedNet + tax)) lineTax = tax;
        }
        const netBeforeTax = net === null || lineTax === null ? null : net - lineTax;
        const effective = discountBasis && gross > 0n && netBeforeTax !== null && netBeforeTax >= 0n && netBeforeTax <= gross
            ? roundRatio((gross - netBeforeTax) * 10000n, gross) : null;
        const percentNet = percentageNet(quantity, rate, gross, percent);
        const fromPercent = percentNet === null ? null : gross - percentNet;
        for (const field of ['discount', 'tax', 'grossLineTotal', 'netLineTotal', 'lineTotal']) {
            if (parseCents(row[field]).invalid) add(index, field, row[field], null, 'Enter a valid nonnegative monetary amount.');
        }
        compare(index, 'grossLineTotal', row.grossLineTotal, extended, 'Quantity × gross unit rate.');
        if (String(row.discountUnclassified ?? '').trim()) {
            add(index, 'discountUnclassified', row.discountUnclassified, null, 'Verify whether this column shows a percentage or a monetary amount.');
        }
        if (row.discountPercentage != null && (percent === null || percent > 1000000n)) {
            add(index, 'discountPercentage', row.discountPercentage, null, 'Enter a percentage from 0 to 100.');
        } else if (effective !== null && fromPercent !== null && !withinRoundingTolerance(fromPercent, gross - netBeforeTax)) {
            add(index, 'discountPercentage', row.discountPercentage, formatCents(effective), 'Effective percentage from gross and net amounts.');
        }
        if (effective !== null) compare(index, 'discount', row.discount, gross - netBeforeTax, 'Gross amount minus net amount before tax.');
        if (fromPercent !== null && discount !== null && discount !== fromPercent) {
            compare(index, 'discount', row.discount, fromPercent, 'Gross amount × the printed discount percentage.');
        }
        const deduction = discount ?? fromPercent ?? (hasDiscount || explicitNet ? null : 0n);
        const expectedDiscount = percent !== null ? fromPercent : discount;
        const expectedNet = gross !== null && expectedDiscount !== null
            && expectedDiscount >= 0n && expectedDiscount <= gross && lineTax !== null
            ? gross - expectedDiscount + lineTax
            : gross !== null && expectedDiscount === null && !hasDiscount && extendedNet !== null && lineTax !== null
                ? extendedNet + lineTax
                : gross !== null && expectedDiscount === null && !hasDiscount && !explicitNet
                    && lineTax !== null ? gross + lineTax : null;
        if (row[netField] == null && expectedNet === null) {
            add(index, netField, null, null, 'A line total cannot be calculated from the available rate and discount evidence.');
        }
        if (gross !== null && deduction !== null && deduction > gross) {
            add(index, 'discount', row.discount, null, 'Discount exceeds the gross amount.');
        } else if (discountBasis && gross !== null && deduction !== null && lineTax !== null) {
            compare(index, netField, row[netField], gross - (fromPercent ?? deduction) + lineTax, 'Gross amount minus the discount plus any tax included in the line total.');
        }
        if (extendedNet !== null && lineTax !== null) {
            compare(index, netField, row[netField], extendedNet + lineTax, 'Quantity × net unit rate plus any tax included in the line total.');
        }
        calculatedLines.push({
            gross: formatCents(gross),
            discount: formatCents(deduction),
            expectedDiscount: formatCents(expectedDiscount),
            expectedNet: formatCents(expectedNet),
            printedNet: formatCents(net),
            effectiveDiscount: effective === null ? null : formatCents(gross - netBeforeTax),
            effectivePercentage: formatCents(effective),
            net: formatCents(netBeforeTax),
            canCompareGenericSubtotal: !hasDiscount && !explicitNet && !taxUnknown && (tax === null || tax === 0n),
        });
    });
    const amounts = (field) => sumCents(calculatedLines.map((line) => parseCents(line[field]).cents));
    const basis = subtotalBasis || (calculatedLines.every((line) => line.canCompareGenericSubtotal) ? 'gross' : null);
    if (basis) compare(null, 'invoiceSubtotal', subtotal, amounts(basis), `Sum of the ${basis} line amounts.`);
    compare(null, 'invoiceLineDiscountSummary', lineDiscountSummary, amounts('discount'), 'Sum of the line discounts.');
    const expectedNetSubtotal = amounts('expectedNet');
    const printedLineSubtotal = amounts('printedNet');
    const printedLineDifference = expectedNetSubtotal === null || printedLineSubtotal === null
        ? null : printedLineSubtotal - expectedNetSubtotal;
    const expectedNetGrandDifference = expectedNetSubtotal === null || parseCents(grandTotal).cents === null
        ? null : expectedNetSubtotal - parseCents(grandTotal).cents;
    if (printedLineDifference !== null && !withinRoundingTolerance(printedLineSubtotal, expectedNetSubtotal)) {
        const row = calculatedLines.findIndex((line) => {
            const printed = parseCents(line.printedNet).cents;
            const expected = parseCents(line.expectedNet).cents;
            return printed !== null && expected !== null && !withinRoundingTolerance(printed, expected);
        });
        if (row >= 0 && !issues.some((issue) => issue.index === row
            && ['lineTotal', 'netLineTotal'].includes(issue.field))) {
            add(row, 'netLineTotal', items[row].netLineTotal ?? items[row].lineTotal,
                calculatedLines[row].expectedNet, 'Printed line amount differs from the calculated net amount.');
        }
    }
    return {
        issues, calculatedLines, expectedNetSubtotal: formatCents(expectedNetSubtotal),
        printedLineSubtotal: formatCents(printedLineSubtotal),
        printedLineDifference: formatCents(printedLineDifference),
        expectedNetGrandDifference: formatCents(expectedNetGrandDifference),
    };
}

export function reconcileInvoiceTotals({
    subtotal,
    headerDiscount,
    headerTax,
    additionalCharges,
    rounding = null,
    grandTotal,
    amountPaid,
    outstandingBalance,
    lineDiscounts = [],
    lineTaxes = [],
    discountScope = 'unresolved',
    subtotalBasis = null,
    taxTreatment = 'unknown',
}) {
    const warnings = [];
    const invalidFields = [];
    const read = (field, value) => {
        const result = parseCents(value);
        if (result.invalid) invalidFields.push(field);
        return result.cents;
    };

    const subtotalCents = read('subtotal', subtotal);
    const headerDiscountCents = read('header discount', headerDiscount);
    const headerTaxCents = read('header tax', headerTax);
    const chargesCents = read('additional charges', additionalCharges);
    const roundingText = String(rounding ?? '').trim();
    const roundingCents = read('rounding adjustment', roundingText.replace(/^-/, '')) ?? 0n;
    const grandTotalCents = read('grand total', grandTotal);
    const amountPaidCents = read('amount paid', amountPaid);
    const outstandingBalanceCents = read('outstanding balance', outstandingBalance);
    const lineDiscountCents = lineDiscounts.map((value) => read('line discount', value));
    const lineTaxCents = lineTaxes.map((value) => read('line tax', value));
    const lineDiscountTotal = sumCents(lineDiscountCents);
    const lineTaxTotal = sumCents(lineTaxCents);

    if (invalidFields.length) warnings.push(`Invalid amount in ${[...new Set(invalidFields)].join(', ')}; correct it before reconciling.`);

    let discountUsed = null;
    if (discountScope === 'invoice') discountUsed = headerDiscountCents;
    else if (discountScope === 'lines') discountUsed = subtotalBasis === 'net' ? 0n : lineDiscountTotal;
    else if (discountScope === 'both' && headerDiscountCents !== null && lineDiscountTotal !== null) {
        discountUsed = headerDiscountCents + (subtotalBasis === 'net' ? 0n : lineDiscountTotal);
    } else {
        warnings.push('Choose whether the invoice discount is header-level, line-level, or both.');
    }

    const taxUsed = headerTaxCents ?? lineTaxTotal ?? 0n;
    const chargesUsed = chargesCents ?? 0n;
    let taxDetailsMismatch = false;
    if (headerTaxCents !== null && lineTaxTotal !== null && !withinRoundingTolerance(headerTaxCents, lineTaxTotal)) {
        taxDetailsMismatch = true;
        warnings.push('Header tax and summed line tax amounts do not equal; verify which values are tax summaries.');
    }

    const blockers = [...invalidFields];
    const unresolved = [];
    if (subtotalCents === null) {
        blockers.push('subtotal');
        warnings.push('Subtotal is missing; enter the invoice value or an explicitly verified amount.');
    }
    if (grandTotalCents === null) {
        blockers.push('grand total');
        warnings.push('Grand total is missing; enter the invoice value.');
    }
    if (discountUsed === null) {
        blockers.push('discount');
        warnings.push('Discount amount is missing for the selected scope.');
    }
    if (discountUsed !== null && subtotalCents !== null && discountUsed > subtotalCents) {
        blockers.push('discount exceeds subtotal');
        warnings.push('The selected discount exceeds subtotal; verify the extracted values.');
    }
    if (taxUsed !== null && taxUsed > 0n && !['inclusive', 'exclusive'].includes(taxTreatment)) {
        blockers.push('tax treatment');
        warnings.push('Choose whether tax is included in or added to the subtotal.');
    }

    const paymentStatus = amountPaidCents === null && outstandingBalanceCents === null
        ? 'not_provided'
        : amountPaidCents === null || outstandingBalanceCents === null || grandTotalCents === null
            ? 'incomplete'
            : withinRoundingTolerance(amountPaidCents + outstandingBalanceCents, grandTotalCents)
                ? 'matched'
                : 'mismatch';
    if (paymentStatus === 'incomplete') warnings.push('Invoice amount paid and outstanding balance cannot be checked unless both are provided.');
    if (paymentStatus === 'mismatch') warnings.push('Invoice amount paid plus outstanding balance does not equal the invoice grand total.');

    let computedCents = null;
    if (!blockers.length) {
        computedCents = subtotalCents - discountUsed;
        computedCents += chargesUsed;
        computedCents += roundingText.startsWith('-') ? -roundingCents : roundingCents;
        if (taxTreatment === 'exclusive') computedCents += taxUsed;
        if (computedCents < 0n) {
            blockers.push('negative total');
            computedCents = null;
            warnings.push('Calculated invoice total is negative; verify the invoice values.');
        }
    }

    const differenceCents = computedCents === null || grandTotalCents === null
        ? null
        : computedCents - grandTotalCents;
    const totalMismatch = differenceCents !== null && !withinRoundingTolerance(computedCents, grandTotalCents);
    if (totalMismatch) warnings.push('Calculated invoice total does not equal the extracted grand total.');
    const difference = differenceCents === null
        ? null
        : `${differenceCents < 0n ? '-' : ''}${formatCents(differenceCents < 0n ? -differenceCents : differenceCents)}`;

    const status = blockers.length || unresolved.length
        ? 'incomplete'
        : totalMismatch || taxDetailsMismatch || paymentStatus === 'mismatch'
            ? 'mismatch'
            : 'matched';

    return {
        status,
        computedTotal: formatCents(computedCents),
        invoiceTotal: formatCents(grandTotalCents),
        difference,
        discountUsed: formatCents(discountUsed),
        taxUsed: formatCents(taxUsed),
        paymentStatus,
        warnings,
    };
}

export function partialInvoiceLine(row, mark) {
    const milli = (value) => {
        const match = /^(\d{1,12})(?:\.(\d{1,3})0*)?$/.exec(String(value ?? ''));
        return match ? BigInt(match[1]) * 1000n + BigInt((match[2] || '').padEnd(3, '0')) : null;
    };
    const originalQuantity = milli(row.quantity);
    const change = milli(mark.candidate);
    const grossRate = decimalUnits(row.gross_unit_price ?? row.grossUnitPrice ?? row.unit_price ?? row.unitPrice, 4);
    const netRate = decimalUnits(row.net_unit_price ?? row.netUnitPrice, 4);
    const percent = decimalUnits(row.discount_percentage ?? row.discountPercentage, 4);
    const originalNet = parseCents(row.net_line_total ?? row.netLineTotal ?? row.line_total ?? row.lineTotal).cents;
    const printedDiscount = parseCents(row.discount_amount ?? row.discountAmount).cents;
    const originalGross = grossRate !== null && originalQuantity !== null
        ? roundRatio(grossRate * originalQuantity, 100000n)
        : parseCents(row.gross_line_total ?? row.grossLineTotal).cents;
    if (originalQuantity === null || change === null || originalQuantity <= 0n || change <= 0n
        || originalNet === null || originalGross === null || row.discount_unclassified || row.discountUnclassified
        || [row.tax_amount, row.taxAmount, row.tax_percentage, row.taxPercentage].some((value) => Number(value))) return null;
    if (grossRate === null) return null;
    const revisedQuantity = mark.field === 'quantity' ? change : originalQuantity - change;
    const removedQuantity = originalQuantity - revisedQuantity;
    if (revisedQuantity < 0n || removedQuantity <= 0n
        || (revisedQuantity === 0n && !mark.allowFull)
        || (revisedQuantity > 0n && revisedQuantity >= originalQuantity)) return null;

    const grossFor = (quantity) => roundRatio(grossRate * quantity, 100000n);
    const grossDeduction = grossFor(removedQuantity);
    const calculatedGross = grossFor(originalQuantity);
    const effectiveDiscount = calculatedGross - originalNet;
    const discountFor = (quantity, gross) => percent !== null
        ? gross - percentageNet(quantity, grossRate, gross, percent)
        : netRate !== null ? gross - roundRatio(netRate * quantity, 100000n)
            : printedDiscount !== null && printedDiscount === effectiveDiscount && quantity === originalQuantity
                ? effectiveDiscount
                : printedDiscount === null && effectiveDiscount === 0n ? 0n : null;
    const calculatedDiscount = discountFor(originalQuantity, calculatedGross);
    const discountDeduction = discountFor(removedQuantity, grossDeduction);
    if (calculatedDiscount === null || discountDeduction === null || discountDeduction < 0n
        || discountDeduction > grossDeduction || calculatedGross - calculatedDiscount !== originalNet) return null;
    const printedGrossLine = parseCents(row.gross_line_total ?? row.grossLineTotal).cents;
    if (printedGrossLine !== null && !withinRoundingTolerance(printedGrossLine, calculatedGross)) return null;
    if (printedDiscount !== null && !withinRoundingTolerance(printedDiscount, calculatedDiscount)) return null;

    const revisedGross = grossFor(revisedQuantity);
    const revisedDiscount = calculatedGross - calculatedDiscount - grossDeduction + discountDeduction;
    const netDeduction = grossDeduction - discountDeduction;
    const revisedNet = originalNet - netDeduction;
    const quantityText = (quantity) => String(quantity / 1000n)
        + (quantity % 1000n ? '.' + String(quantity % 1000n).padStart(3, '0').replace(/0+$/, '') : '');
    return {
        proposedQuantity: quantityText(revisedQuantity),
        quantityDeduction: quantityText(removedQuantity),
        proposedGrossLine: formatCents(revisedGross),
        proposedDiscount: formatCents(revisedDiscount),
        proposedLine: formatCents(revisedNet),
        grossDeduction: formatCents(grossDeduction),
        discountDeduction: formatCents(discountDeduction),
        deduction: formatCents(netDeduction),
    };
}
