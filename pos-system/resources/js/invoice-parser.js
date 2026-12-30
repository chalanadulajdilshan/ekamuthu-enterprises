import { classifyInvoiceHeading, DISCOUNT_HEADING, invoiceDiscountColumn, supplierDocumentHold } from './invoice-semantics.js';

const AMOUNT_TOKEN = String.raw`(?:\(?-?\s*(?:\b[A-Z]{3}\b\s*)?[$€£₹]?\s*[\d][\d,]*(?:\.\d+)?\s*\)?)`;
export const OCR_REVIEW_THRESHOLD = 90;

function normalizeText(value) {
    return String(value || '').replace(/\s+/g, ' ').trim();
}

function toAmount(value) {
    if (value === null || value === undefined || value === '') return null;
    let text = String(value).replace(/[^\d,.-]/g, '').trim();
    if (!/\d/.test(text)) return null;
    const comma = text.lastIndexOf(',');
    const dot = text.lastIndexOf('.');
    if (comma > dot) {
        text = text.replace(/\./g, '').replace(',', '.');
    } else {
        text = text.replace(/,/g, '');
    }
    const amount = Number(text);
    return Number.isFinite(amount) ? amount : null;
}

function valueForLabel(lines, pattern) {
    for (const line of lines) {
        const regex = new RegExp(String.raw`^${pattern}(?:\s*[:#-]\s*|\s+)(.+)$`, 'i');
        const match = line.match(regex);
        if (match?.[1]) return { value: normalizeText(match[1]), line };
    }
    return null;
}

function identifierForLabel(lines, pattern) {
    const field = valueForLabel(lines, pattern);
    if (!field) return null;
    const token = field.value.match(/^[A-Z0-9][A-Z0-9._/-]*/i)?.[0];
    return token ? { ...field, value: token } : field;
}

function dateValue(value) {
    if (!value) return null;
    const iso = value.match(/\b(20\d{2})[-/.](\d{1,2})[-/.](\d{1,2})\b/);
    if (iso) return `${iso[1]}-${iso[2].padStart(2, '0')}-${iso[3].padStart(2, '0')}`;
    const named = value.match(/\b(\d{1,2})[\s/-]+([A-Za-z]{3,9})[\s,-]+(20\d{2})\b/);
    if (named) {
        const month = new Date(`${named[2]} 1, ${named[3]}`).getMonth() + 1;
        if (month >= 1 && month <= 12) return `${named[3]}-${String(month).padStart(2, '0')}-${named[1].padStart(2, '0')}`;
    }
    const numeric = value.match(/\b(\d{1,2})[/-](\d{1,2})[/-](20\d{2})\b/);
    if (numeric && (Number(numeric[1]) > 12 || Number(numeric[2]) > 12)) {
        const day = Number(numeric[1]) > 12 ? numeric[1] : numeric[2];
        const month = Number(numeric[1]) > 12 ? numeric[2] : numeric[1];
        return `${numeric[3]}-${month.padStart(2, '0')}-${day.padStart(2, '0')}`;
    }
    return null;
}

function confidenceForTokens(tokens, words) {
    if (!tokens.length || !Array.isArray(words) || !words.length) return null;
    const encompassingWords = words.filter((entry) => {
        const wordTokens = normalizeText(entry.text).toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
        return tokens.every((token) => wordTokens.includes(token)) && Number.isFinite(Number(entry.confidence));
    });
    if (encompassingWords.length) {
        return Math.round(encompassingWords.reduce((sum, word) => sum + Number(word.confidence), 0) / encompassingWords.length);
    }

    const matchedWords = new Set();
    for (const token of tokens) {
        const word = words.find((entry) => {
            const wordTokens = normalizeText(entry.text).toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
            return wordTokens.includes(token) && Number.isFinite(Number(entry.confidence));
        });
        if (word) matchedWords.add(word);
    }
    const confidences = [...matchedWords].map((word) => Number(word.confidence));
    return confidences.length ? Math.round(confidences.reduce((sum, score) => sum + score, 0) / confidences.length) : null;
}

function confidenceFor(value, words) {
    const tokens = normalizeText(value).toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
    return confidenceForTokens(tokens, words);
}

function lineConfidence(line, words) {
    const tokens = normalizeText(line).toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
    return confidenceForTokens(tokens, words);
}

function lineAmountsReconcile(quantity, unitPrice, discount, tax, lineTotal) {
    if (![quantity, unitPrice, lineTotal].every((value) => Number.isFinite(value)) || quantity <= 0 || unitPrice < 0) {
        return false;
    }

    const base = quantity * unitPrice;
    const taxes = tax === null ? [0] : [tax, base * tax / 100];
    const tolerance = 0.051;
    return taxes.some((taxAmount) => Math.abs(base - (discount ?? 0) + taxAmount - lineTotal) <= tolerance);
}

function amountField(lines, labelPattern) {
    const label = new RegExp(String.raw`^\s*(?:${labelPattern})\b(?=\s|[:#(-]|$)`, 'i');
    for (const line of lines) {
        if (!label.test(line)) continue;
        if (/\b(?:registration|registered|reg\.?|tax\s*(?:identification|id)|tin|vat\s*(?:number|no\.?|id))\b/i.test(line)) continue;
        const match = line.match(new RegExp(String.raw`(${AMOUNT_TOKEN})\s*$`));
        if (!match || line.slice(match.index + match[0].length).trim().startsWith('%')) continue;
        return { value: toAmount(match[1]), raw: normalizeText(match[1]), line };
    }
    return { value: null, raw: null, line: null };
}

function columnRole(value) {
    const text = normalizeText(value).toLowerCase();
    if (/^(?:pack|package size|pack size)$/.test(text)) return 'packageSize';
    const discount = invoiceDiscountColumn(text);
    if (discount) return discount;
    if (/\b(?:line\s*(?:total|amount)|total|amount|value)\b/.test(text)) return 'lineTotal';
    if (/\b(?:vat|gst|tax)\b/.test(text)) return 'tax';
    if (/\b(?:qty|quantity)\b/.test(text)) return 'quantity';
    if (/\b(?:unit\s*(?:price|cost)|rate|price|cost)\b/.test(text)) return 'unitPrice';
    if (/\b(?:unit|uom)\b/.test(text)) return 'unit';
    if (/\b(?:item\s*)?(?:code|sku|barcode|product\s*code)\b/.test(text)) return 'code';
    if (/\b(?:description|item|product|details)\b/.test(text)) return 'description';
    return null;
}

const DISCOUNT_ROLES = ['discount', 'discountPercentage', 'discountUnclassified'];

function normalizedLayoutItems(items) {
    return (Array.isArray(items) ? items : []).map((item) => ({
        text: normalizeText(item.text ?? item.str),
        x: Number(item.x ?? item.transform?.[4]),
        y: Number(item.y ?? item.transform?.[5]),
        width: Number(item.width) || 0,
        pageNumber: Number(item.pageNumber) || 1,
        confidence: Number.isFinite(Number(item.confidence)) ? Number(item.confidence) : null,
    })).filter((item) => item.text && Number.isFinite(item.x) && Number.isFinite(item.y));
}

function groupLayoutItems(items, tolerance = 2.5) {
    const groups = [];
    for (const item of [...items].sort((a, b) => b.y - a.y || a.x - b.x)) {
        let group = groups.find((candidate) =>
            candidate.pageNumber === item.pageNumber && Math.abs(candidate.y - item.y) <= tolerance);
        if (!group) {
            group = { pageNumber: item.pageNumber, y: item.y, items: [] };
            groups.push(group);
        }
        group.items.push(item);
        group.y = group.items.reduce((sum, entry) => sum + entry.y, 0) / group.items.length;
    }
    return groups.sort((a, b) => a.pageNumber - b.pageNumber || b.y - a.y);
}

function layoutLineText(items) {
    return normalizeText([...items].sort((a, b) => a.x - b.x).map((item) => item.text).join(' '));
}

export function pdfTextFromLayout(layoutItems) {
    return groupLayoutItems(normalizedLayoutItems(layoutItems))
        .map((group) => layoutLineText(group.items))
        .filter(Boolean)
        .join('\n');
}

// Diagnostic candidates only. Never feed inferred regions back into financial parsing.
export function candidateRegions(words, pdfHeight = 0) {
    const groups = groupLayoutItems(normalizedLayoutItems(words.slice(0, 2500)));
    const regions = [];
    let table = false, anchors = [];
    for (const group of groups) {
        const items = group.items.slice().sort((a,b) => a.x-b.x);
        const text = layoutLineText(items);
        const y = pdfHeight - group.y;
        const left = items[0].x, right = Math.max(...items.map(i => i.x+i.width));
        const columns = [];
        for (let i=0;i<items.length;i++) {
            const first=items[i], next=items[i+1], pair=first.text+' '+next?.text;
            const combined=next && /^(?:unit price|unit cost|line total|net amount|discount %|item code|product code)$/i.test(pair)
                && next.x-first.x-first.width<Math.max(12,first.width*.75);
            const role=columnRole(combined?pair:first.text);
            if(role) columns.push({role,x:first.x});
            if(combined) i++;
        }
        const heading = new Set(columns.map(c=>c.role)).size >= 3 && !/\d/.test(text);
        if (/^(?:grand total|sub\s*total|total|balance|amount due|net payable|tax|vat)\b/i.test(text) && !heading) {
            table = false; anchors=[];
            regions.push({type:'footer',left,right,y});
        } else if (heading) {
            table = true; anchors=columns;
            regions.push({type:'headings',columns,left,right,y});
        } else {
            const type = table ? 'table band' : /bill to|customer|sold to/i.test(text) ? 'customer'
                : /order|delivery|invoice|date/i.test(text) ? 'invoice header' : 'possible supplier or other text';
            const label = /sales order|\bs\/?o\b/i.test(text) ? 'sales order'
                : /deliver(?:y|ed)/i.test(text) ? 'delivery'
                : /invoice.*date/i.test(text) ? 'invoice date'
                : /invoice.*(?:number|no\b|#)/i.test(text) ? 'invoice number'
                : /supplier|vendor/i.test(text) ? 'supplier' : undefined;
            const cells=anchors.map(({role,x},index)=>{
                const next=anchors[index+1]?.x ?? Infinity;
                const inBand=items.filter(item=>item.x>=x-5 && item.x<next-5);
                if(!inBand.length) return null;
                return {role,left:inBand[0].x,right:Math.max(...inBand.map(item=>item.x+item.width))};
            }).filter(Boolean);
            regions.push({type,label,left,right,y,...(cells.length?{cells}:{})});
        }
    }
    return regions.slice(0,200);
}

function layoutTableHeader(groups) {
    for (const group of groups) {
        const roleItems = group.items.map((item) => ({ item, role: columnRole(item.text) }))
            .filter(({ role }) => ['code', 'description', 'quantity', 'unit', 'packageSize', 'unitPrice', ...DISCOUNT_ROLES, 'tax', 'lineTotal'].includes(role));
        const roles = new Set(roleItems.map(({ role }) => role));
        if (!['code', 'description', 'quantity', 'unitPrice', 'lineTotal'].every((role) => roles.has(role))) continue;

        const columns = {};
        for (const { item, role } of roleItems) {
            if (columns[role] === undefined || item.x < columns[role]) columns[role] = item.x;
        }
        if (new Set(Object.values(columns)).size !== Object.values(columns).length) continue;
        return { y: group.y, pageNumber: group.pageNumber, columns };
    }
    return null;
}

function parseLayoutLineItems(layoutItems, words) {
    const itemsByPage = new Map();
    for (const item of normalizedLayoutItems(layoutItems)) {
        itemsByPage.set(item.pageNumber, [...(itemsByPage.get(item.pageNumber) || []), item]);
    }

    const parsed = [];
    for (const pageItems of itemsByPage.values()) {
        const groups = groupLayoutItems(pageItems);
        const header = layoutTableHeader(groups);
        if (!header) continue;
        const roles = Object.entries(header.columns).sort((left, right) => left[1] - right[1]);
        const codeStart = header.columns.code;
        const codeEnd = roles[roles.findIndex(([role]) => role === 'code') + 1]?.[1] ?? Infinity;
        const firstColumn = roles[0][1];
        let anchors = pageItems.filter((item) => item.y < header.y && item.x < firstColumn
            && /^\d{1,3}[.)]?$/.test(item.text));
        if (!anchors.length) {
            anchors = pageItems.filter((item) => item.y < header.y && item.x >= codeStart && item.x < codeEnd
                && (codeAtStart(item.text) || /^\d{2,}$/.test(item.text)));
        }
        anchors = anchors.sort((a, b) => b.y - a.y).filter((item, index, list) =>
            index === 0 || Math.abs(item.y - list[index - 1].y) > 2.5);

        const summaryRows = groups.filter((group) => group.pageNumber === header.pageNumber
            && group.y < header.y && group.items.some((item) =>
                /^\s*(?:sub[\s-]?total|vat\b|gst\b|tax\b|discount\b|grand\s+total|total\s+due|invoice\s+total)\b/i.test(item.text)));
        for (const [index, anchor] of anchors.entries()) {
            const previousY = index === 0 ? header.y : anchors[index - 1].y;
            const nextY = anchors[index + 1]?.y
                ?? summaryRows.find((group) => group.y < anchor.y)?.y
                ?? anchor.y - 20;
            const top = (previousY + anchor.y) / 2;
            const bottom = (anchor.y + nextY) / 2;
            const rowItems = pageItems.filter((item) => item.y <= top && item.y >= bottom
                && item.y < header.y && !summaryRows.some((group) => Math.abs(group.y - item.y) <= 2.5));
            const cells = {};
            for (const [roleIndex, [role, start]] of roles.entries()) {
                const nextStart = roles[roleIndex + 1]?.[1] ?? Number.POSITIVE_INFINITY;
                cells[role] = layoutLineText(rowItems.filter((item) => item.x >= start && item.x < nextStart));
            }
            const quantity = quantityInCell(cells.quantity);
            const row = itemFromColumns({
                code: cells.code || null,
                description: cells.description,
                quantity: quantity.value,
                unit: cells.unit || quantity.unit,
                unitPrice: amountInCell(cells.unitPrice),
                discountCells: cells,
                tax: amountInCell(cells.tax),
                lineTotal: amountInCell(cells.lineTotal),
                raw: roles.map(([role]) => cells[role]).filter(Boolean).join(' | '),
                words,
                hasHeader: true,
                ambiguousColumns: false,
            });
            if (row) {
                if (cells.packageSize) row.packageSize = cells.packageSize;
                parsed.push(row);
            }
        }
    }
    return parsed;
}

function sectionHeader(layoutItems, pattern) {
    return layoutItems.find((item) => pattern.test(item.text));
}

function phoneFromText(value) {
    const text = String(value || '');
    const labeled = text.match(/\b(?:telephone|tel\.?|phone|mobile)\s*[:#-]?\s*(\+?\d[\d\s()./-]*\d)/i);
    return labeled?.[1]?.trim() || null;
}

function emailFromText(value) {
    return String(value || '').match(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i)?.[0] || null;
}

function invoiceNumberField(lines) {
    for (const line of lines) {
        const labeled = line.match(/\b(?:supplier\s+)?invoice\s*(?:number|no\.?|#)\s*[:#-]\s*([A-Z0-9][A-Z0-9._/-]*)/i);
        if (labeled) return { value: labeled[1], line };
        const simple = line.match(/^\s*invoice\s*[:#-]\s*([A-Z0-9][A-Z0-9._/-]*)/i);
        if (simple) return { value: simple[1], line };
    }
    return null;
}

function parseLayoutHeader(layoutItems, groups) {
    const items = normalizedLayoutItems(layoutItems);
    if (!items.length) return {};
    const lines = groups.map((group) => layoutLineText(group.items));
    const allText = lines.join('\n');
    const customerHeading = sectionHeader(items, /^(?:bill\s+to|customer\s+details?|customer\s+information)$/i);
    const supplierHeading = sectionHeader(items, /^(?:supplier|vendor)\s+(?:details?|information)$/i);
    const headingY = Math.max(customerHeading?.y ?? -Infinity, supplierHeading?.y ?? -Infinity);
    const sectionPage = supplierHeading?.pageNumber ?? customerHeading?.pageNumber;
    const nextSectionY = groups.filter((group) => group.pageNumber === sectionPage && group.y < headingY)
        .filter((group) => group.items.some((item) => /\b(?:purchase\s+(?:reference|order)|invoice\s+items)\b/i.test(item.text)))
        .reduce((lowest, group) => Math.max(lowest, group.y), -Infinity);
    const divider = customerHeading && supplierHeading
        ? (customerHeading.x + supplierHeading.x) / 2
        : null;
    const sectionLines = (heading, type) => {
        if (!heading) return [];
        return groups.filter((group) => group.pageNumber === heading.pageNumber
            && group.y < heading.y && group.y > (nextSectionY === -Infinity ? heading.y - 120 : nextSectionY))
            .map((group) => layoutLineText(group.items.filter((item) => type === 'customer'
                ? (divider === null ? item.x >= heading.x - 5 : item.x < divider)
                : (divider === null ? item.x >= heading.x - 5 : item.x >= divider))))
            .filter(Boolean);
    };
    const customerLines = sectionLines(customerHeading, 'customer');
    const supplierLines = sectionLines(supplierHeading, 'supplier');
    const meaningful = (line) => !/^(?:supplier|vendor|customer|bill\s+to|ship\s+to|sold\s+to|consignee|supplier\s+code|customer\s+code|payment\s+terms|address|phone|tel\.?|email)\b/i.test(line);
    const firstValue = (sectionLines) => sectionLines.find(meaningful) || '';
    const labeledValue = (sectionLines, pattern) => {
        for (const line of sectionLines) {
            const match = line.match(new RegExp(String.raw`(?:^|\b)${pattern}\s*[:#-]?\s*(.+)$`, 'i'));
            if (match?.[1]) return normalizeText(match[1]);
        }
        return '';
    };
    const addressValue = (sectionLines) => sectionLines.find((line) =>
        /^(?:address\s*[:#-]?\s*|no\.?\s+\d|[\d,]+\s+.*\b(?:road|street|lane|avenue|highway)\b)/i.test(line)) || '';
    const fieldValue = (pattern) => {
        for (const line of lines) {
            const match = line.match(new RegExp(String.raw`(?:^|\s)${pattern}\s*[:#-]?\s*(.+)$`, 'i'));
            if (match?.[1]) return normalizeText(match[1]);
        }
        return '';
    };

    return {
        supplierName: firstValue(supplierLines),
        supplierCode: labeledValue(supplierLines, String.raw`(?:supplier|vendor)\s+(?:code|id|number|no\.?)`),
        supplierAddress: addressValue(supplierLines),
        supplierPhone: phoneFromText(supplierLines.join(' ')) || phoneFromText(allText),
        supplierEmail: emailFromText(supplierLines.join(' ')) || emailFromText(allText),
        supplierVatNumber: fieldValue(String.raw`(?:vat|tax)\s+(?:registration|reg\.?|identification)\s*(?:number|no\.?|id)`),
        paymentTerms: fieldValue(String.raw`payment\s+terms?`),
        deliveryNoteNumber: fieldValue(String.raw`(?:delivery|dispatch)\s+note(?:\s+(?:number|no\.?|#))?`),
        customerName: firstValue(customerLines),
        customerCode: labeledValue(customerLines, String.raw`customer\s+(?:code|id|number|no\.?)`),
        customerAddress: addressValue(customerLines),
        customerPhone: phoneFromText(customerLines.join(' ')),
        customerEmail: emailFromText(customerLines.join(' ')),
        allText,
    };
}

function findTableHeader(lines) {
    for (const [index, line] of lines.entries()) {
        const delimited = /[|\t]/.test(line);
        const withoutDiscount = delimited ? line : line.replace(DISCOUNT_HEADING, (heading) => ' '.repeat(heading.length));
        const cells = delimited
            ? line.split(/[|\t]+/).map(normalizeText)
            : [line];
        const columns = {};
        if (delimited) {
            cells.forEach((cell, cellIndex) => {
                const role = columnRole(cell);
                if (role && columns[role] === undefined) columns[role] = cellIndex;
            });
        } else {
            const patterns = {
                quantity: /\b(?:qty|quantity)\b/i,
                unitPrice: /\b(?:unit\s*(?:price|cost)|rate|price|cost)\b/i,
                lineTotal: /\b(?:line\s*(?:total|amount)|total|amount|value)\b/i,
                tax: /\b(?:vat|gst|tax)\b/i,
            };
            Object.entries(patterns).forEach(([role, pattern]) => {
                if (pattern.test(withoutDiscount)) columns[role] = 0;
            });
        }
        if (columns.quantity === undefined || columns.unitPrice === undefined || columns.lineTotal === undefined) continue;

        const numericRoles = delimited
            ? cells.map((cell, cellIndex) => ({ role: columnRole(cell), index: cellIndex }))
                .filter(({ role }) => ['quantity', 'unitPrice', ...DISCOUNT_ROLES, 'tax', 'lineTotal'].includes(role))
                .sort((left, right) => left.index - right.index)
                .map(({ role }) => role)
            : [
                ['quantity', /\b(?:qty|quantity)\b/i],
                ['unitPrice', /\b(?:unit\s*(?:price|cost)|rate|price|cost)\b/i],
                ['tax', /\b(?:vat|gst|tax)\b/i],
                ['lineTotal', /\b(?:line\s*(?:total|amount)|total|amount|value)\b/i],
            ].map(([role, pattern]) => ({ role, index: withoutDiscount.search(pattern) }))
                .filter(({ index }) => index >= 0)
                .concat(Array.from(line.matchAll(DISCOUNT_HEADING), (match) => ({
                    role: invoiceDiscountColumn(match[0]), index: match.index,
                })).filter(({ role }) => role))
                .sort((left, right) => left.index - right.index)
                .map(({ role }) => role);

        if (new Set(numericRoles).size !== numericRoles.length) continue;
        return { index, delimited, cells, columns, numericRoles };
    }
    return null;
}

function amountInCell(value) {
    const match = String(value || '').match(new RegExp(AMOUNT_TOKEN));
    return match ? toAmount(match[0]) : null;
}

function quantityInCell(value) {
    const match = String(value || '').match(new RegExp(String.raw`^\s*(${AMOUNT_TOKEN})(?:\s*(.*))?$`));
    return match ? { value: toAmount(match[1]), unit: normalizeText(match[2]) || null } : { value: null, unit: null };
}

function codeAtStart(line) {
    const token = line.match(/^\s*([^\s|]{2,40})(?=\s|\||$)/)?.[1] || null;
    if (!token || !((/[A-Z]/i.test(token) && /\d/.test(token)) || /^\d{8,14}$/.test(token))) return null;
    return /^[A-Z0-9._/-]{2,40}$/i.test(token) ? token : null;
}

function codePrefix(line) {
    const first = line.match(/^\s*([^\s|]+)/);
    if (!first) return null;
    const firstToken = first[1];
    if (codeAtStart(firstToken)) return { code: firstToken, length: first[0].length };

    if (/^[A-Z][A-Z0-9]*[-/]$/i.test(firstToken)) {
        const remainder = line.slice(first[0].length);
        const second = remainder.match(/^\s*([A-Z0-9][A-Z0-9._/-]*\d[A-Z0-9._/-]*)/i);
        if (second) {
            return {
                code: `${firstToken}${second[1]}`,
                length: first[0].length + second[0].length,
            };
        }
    }

    return null;
}

function normalizeProductCode(value) {
    return normalizeText(value).toUpperCase().replace(/\s*([./-])\s*/g, '$1').replace(/\s+/g, '');
}

function itemFromColumns({ code, description, quantity, unit, unitPrice, discount = null, discountCells = {}, tax, lineTotal, raw, words, hasHeader, ambiguousColumns = false }) {
    const name = normalizeText(description).replace(/^[|:,-]+|[|:,-]+$/g, '').trim();
    if (!name || quantity === null || unitPrice === null || lineTotal === null) return null;
    const confidence = lineConfidence(raw, words);
    discount = amountInCell(discountCells.discount) ?? discount;
    let discountPercentage = amountInCell(discountCells.discountPercentage);
    let discountUnclassified = amountInCell(discountCells.discountUnclassified);
    const gross = quantity * unitPrice;
    if (discountUnclassified !== null) {
        const cell = String(discountCells.discountUnclassified);
        const within = (deduction) => Math.abs(gross - deduction + (tax ?? 0) - lineTotal) <= 0.051;
        const money = within(discountUnclassified);
        const percent = discountUnclassified <= 100 && within(gross * discountUnclassified / 100);
        if (discountPercentage === null && (cell.includes('%') || (percent && !money))) {
            discountPercentage = discountUnclassified;
            discountUnclassified = null;
        } else if (discount === null && (/\b(?:LKR|Rs\.?)\b|[$€£]/i.test(cell) || (money && !percent) || discountUnclassified === 0)) {
            discount = discountUnclassified;
            discountUnclassified = null;
        }
    }
    const discountFromPercent = discountPercentage === null ? null : gross * discountPercentage / 100;
    const reconciles = discountUnclassified === null
        && (discount === null || discountFromPercent === null || Math.abs(discount - discountFromPercent) <= 0.051)
        && lineAmountsReconcile(quantity, unitPrice, discount ?? discountFromPercent, tax, lineTotal);
    const rawCode = normalizeText(code) || null;
    return {
        name,
        code: rawCode,
        normalizedCode: rawCode ? normalizeProductCode(rawCode) : null,
        barcode: rawCode && /^\d{8,}$/.test(rawCode) ? rawCode : null,
        description: name,
        quantity,
        unit: normalizeText(unit) || null,
        unitPrice,
        discount,
        discountPercentage,
        discountUnclassified,
        tax,
        lineTotal,
        raw,
        confidence,
        ambiguousColumns,
        needsReview: !reconciles || (ambiguousColumns && !hasHeader),
    };
}

function parseDelimitedItem(line, header, words) {
    const cells = line.split(/[|\t]+/).map(normalizeText);
    const at = (role) => header.columns[role] === undefined ? '' : (cells[header.columns[role]] || '');
    const qty = quantityInCell(at('quantity'));
    const code = at('code') || codeAtStart(cells[0] || '');
    const description = at('description') || cells.find((cell, index) =>
        index !== header.columns.code && index !== header.columns.quantity
        && index !== header.columns.unit && index !== header.columns.unitPrice
        && !DISCOUNT_ROLES.some((role) => index === header.columns[role]) && index !== header.columns.tax
        && index !== header.columns.lineTotal && /[A-Za-z]/.test(cell)) || '';
    return itemFromColumns({
        code: code ? normalizeText(code) : null,
        description,
        quantity: qty.value,
        unit: at('unit') || qty.unit,
        unitPrice: amountInCell(at('unitPrice')),
        discountCells: Object.fromEntries(DISCOUNT_ROLES.map((role) => [role, at(role)])),
        tax: amountInCell(at('tax')),
        lineTotal: amountInCell(at('lineTotal')),
        raw: line,
        words,
        hasHeader: true,
    });
}

function parseIndexedDelimitedItem(line, words) {
    const cells = line.split(/[|\t]+/).map(normalizeText).filter(Boolean);
    if (cells.length < 5 || !/^\d{1,3}[.)]?$/.test(cells[0])) return null;

    const quantityHasUnitCell = cells.length >= 6 && amountInCell(cells[cells.length - 4]) !== null;
    const quantityIndex = quantityHasUnitCell ? cells.length - 4 : cells.length - 3;
    const codeCandidate = cells[1] || '';
    const hasCode = codeCandidate.length <= 40 && !/\s/.test(codeCandidate)
        && /[A-Za-z]/.test(codeCandidate) && /[A-Z0-9._/-]/i.test(codeCandidate)
        && cells[2] && /\s/.test(cells[2]);
    const code = hasCode ? codeCandidate : null;
    const descriptionStart = hasCode ? 2 : 1;
    const description = cells.slice(descriptionStart, quantityIndex).join(' ');
    const quantity = quantityInCell(cells[quantityIndex] || '');
    return itemFromColumns({
        code,
        description,
        quantity: quantity.value,
        unit: quantityHasUnitCell ? cells[quantityIndex + 1] : quantity.unit,
        unitPrice: amountInCell(cells[cells.length - 2]),
        discount: null,
        tax: null,
        lineTotal: amountInCell(cells[cells.length - 1]),
        raw: line,
        words,
        hasHeader: false,
        ambiguousColumns: false,
    });
}

function parseUndelimitedItem(line, header, words) {
    const rowNumber = line.match(/^\s*\d{1,3}[.)]?\s+/);
    const body = rowNumber ? line.slice(rowNumber[0].length) : line;
    const prefix = codePrefix(body);
    if (!prefix && !header && !rowNumber) return null;
    const code = prefix?.code || null;
    const unlabeledCodeLikePrefix = !prefix && header
        && /^[A-Z][A-Z0-9@._/-]{1,39}(?=\s)/i.test(body);
    const lineWithoutCode = prefix
        ? body.slice(prefix.length)
        : unlabeledCodeLikePrefix
            ? body.replace(/^[^\s]+/, (token) => ' '.repeat(token.length))
            : body;
    const numbers = [];
    const pattern = /\d[\d,]*(?:\.\d+)?/g;
    let match;
    while ((match = pattern.exec(lineWithoutCode))) {
        const value = toAmount(match[0]);
        if (value !== null) numbers.push({ value, raw: match[0], index: match.index, end: pattern.lastIndex });
    }
    if (numbers.length < 3) return null;

    let selected;
    let inferredUniquePair = false;
    if (header) {
        if (numbers.length >= header.numericRoles.length) {
            selected = numbers.slice(-header.numericRoles.length);
        } else {
            selected = numbers.slice(-3);
        }
    } else {
        const total = numbers[numbers.length - 1];
        const pairs = [];
        for (let quantityIndex = 0; quantityIndex < numbers.length - 2; quantityIndex++) {
            for (let priceIndex = quantityIndex + 1; priceIndex < numbers.length - 1; priceIndex++) {
                const quantity = numbers[quantityIndex].value;
                const unitPrice = numbers[priceIndex].value;
                if (quantity > 0 && Math.abs(quantity * unitPrice - total.value) <= 0.051) {
                    pairs.push({ quantityIndex, priceIndex });
                }
            }
        }
        if (pairs.length === 1) {
            selected = [numbers[pairs[0].quantityIndex], numbers[pairs[0].priceIndex], total];
            inferredUniquePair = true;
        } else {
            selected = [numbers[0], numbers[1], total];
        }
    }

    const roles = header?.numericRoles?.length >= 3
        && numbers.length >= header.numericRoles.length
        ? header.numericRoles
        : ['quantity', 'unitPrice', 'lineTotal'];
    const values = {};
    roles.forEach((role, index) => {
        if (selected[index]) values[role] = selected[index];
    });
    const quantity = values.quantity;
    const unitPrice = values.unitPrice;
    const lineTotal = values.lineTotal;
    if (!quantity || !unitPrice || !lineTotal) return null;

    const descriptionEnd = quantity.index;
    let description = lineWithoutCode.slice(0, descriptionEnd).trim();
    description = description.replace(/^[|:,-]+|[|:,-]+$/g, '').trim();
    const unit = lineWithoutCode.slice(quantity.end, unitPrice.index).replace(/[|]/g, ' ').trim();
    const discountCells = Object.fromEntries(DISCOUNT_ROLES.map((role) => [
        role, values[role] ? lineWithoutCode.slice(values[role].index, values[role].end)
            + (lineWithoutCode.slice(values[role].end).trimStart().startsWith('%') ? '%' : '') : '',
    ]));
    const tax = values.tax?.value ?? null;
    const hasExtraNumericColumns = numbers.length > 3 && !header && !inferredUniquePair;
    return itemFromColumns({
        code,
        description,
        quantity: quantity.value,
        unit,
        unitPrice: unitPrice.value,
        discountCells,
        tax,
        lineTotal: lineTotal.value,
        raw: line,
        words,
        hasHeader: Boolean(header),
        ambiguousColumns: hasExtraNumericColumns,
    });
}

// Some forms repeat label/value groups on several lines for each product.
// Require an explicit first label and finish the group before the next one.
function parseLabelledProducts(lines, words) {
    const pattern = /(?:^|\s)(item code|product code|stock code|code|description|item description|qty|quantity|uom|unit price|unit|rate|purchase rate|disc(?:ount)? amt|discount amount|dis(?:c(?:ount)?)?%|line total|net amount|amount)\s*:/gi;
    const rows = [];
    let cells = {};
    let raw = [];
    let firstRole;
    const flush = () => {
        if (cells.description && cells.quantity !== undefined && cells.unitPrice !== undefined && cells.lineTotal !== undefined) {
            const row = itemFromColumns({
                code: cells.code, description: cells.description, quantity: quantityInCell(cells.quantity).value,
                unit: cells.unit, tax: null, unitPrice: amountInCell(cells.unitPrice), lineTotal: amountInCell(cells.lineTotal),
                discountCells: cells, raw: raw.join('\n'), words, hasHeader: true,
            });
            if (row) rows.push(row);
            else rows.push({ code: cells.code || null, name: cells.description, description: cells.description,
                unit: cells.unit || null, quantity: quantityInCell(cells.quantity).value, unitPrice: amountInCell(cells.unitPrice),
                lineTotal: amountInCell(cells.lineTotal), discountPercentage: amountInCell(cells.discountPercentage),
                discount: amountInCell(cells.discount), raw: raw.join('\n'), needsReview: true, confidence: null });
        }
        cells = {};
        raw = [];
    };
    for (const line of lines) {
        const labels = [...line.matchAll(pattern)];
        if (!labels.length || labels[0].index !== 0) {
            if (raw.length) flush();
            firstRole = null;
            continue;
        }
        const role = columnRole(labels[0][1]);
        if (role === firstRole) flush();
        if (!raw.length) firstRole = role;
        raw.push(line);
        for (const [i, label] of labels.entries()) {
            const key = columnRole(label[1]);
            if (!key || Object.hasOwn(cells, key)) return [];
            cells[key] = line.slice(label.index + label[0].length, labels[i + 1]?.index).trim();
        }
    }
    flush();
    return rows;
}

function parseLineItems(lines, words, header) {
    const labelled = parseLabelledProducts(lines, words);
    if (labelled.length && !header?.delimited) return labelled;
    const ignored = /\b(?:sub[\s-]?(?:total|lets?)|grand\s+total|invoice\s+total|total\s+due|balance|amount\s+paid|vat|tax|discount|freight|shipping|delivery|charges?|supplier|vendor|invoice|purchase\s+(?:order|reference)|reference|ref\.?|due\s+date|payment\s+due|payment\s+terms?|payable\s+by|date|telephone|phone|mobile|email|e-mail|address|customer|bill\s+to|ship\s+to|sold\s+to|consignee|street|road|avenue|lane|boulevard|postal|zip)\b/i;
    const summary = /^\s*(?:sub[\s-]?(?:total|lets?)|grand\s+total|invoice\s+total|total\s+due|balance|amount\s+paid|vat|tax|discount|freight|shipping|delivery|charges?)\b/i;
    const rows = [];
    const start = header ? header.index + 1 : 0;
    for (const line of lines.slice(start)) {
        if (!line) continue;
        if (summary.test(line)) {
            if (rows.length) break;
            continue;
        }
        const rowNumber = line.match(/^\s*\d{1,3}[.)]?\s+/);
        const numberedCode = rowNumber && codePrefix(line.slice(rowNumber[0].length));
        const addressLike = /^\s*(?:no\.?\s*#?\s*\d+|#\s*\d+)/i.test(line)
            || (/^\s*\d{1,5}\s+[A-Za-z]+\b/i.test(line) && !numberedCode);
        if (ignored.test(line) || addressLike || findTableHeader([line])) continue;
        const row = header?.delimited
            ? parseDelimitedItem(line, header, words)
            : parseIndexedDelimitedItem(line, words) || parseUndelimitedItem(line, header, words);
        if (row) {
            rows.push(row);
        } else if (rows.length && line.length <= 120 && !/^\s*(?:page|continued)\b/i.test(line)) {
            const previous = rows[rows.length - 1];
            previous.name = normalizeText(`${previous.name} ${line}`);
            previous.description = previous.name;
            previous.raw = `${previous.raw}\n${line}`;
            previous.confidence = lineConfidence(previous.raw, words);
        }
    }
    return rows;
}

// Keep Tesseract word positions. Convert image coordinates into the same
// top-to-bottom order as PDF text, grouped on the observed line baseline.
export function rasterWords(blocks) {
    return (blocks || []).flatMap((block) => (block.paragraphs || []).flatMap((paragraph) =>
        (paragraph.lines || []).flatMap((line) => (line.words || []).map(({ text, confidence, bbox }) => ({
            text, confidence, x: bbox?.x0, y: -line.bbox?.y0, width: bbox?.x1 - bbox?.x0,
        })))));
}

function rasterTable(words) {
    const groups = groupLayoutItems(normalizedLayoutItems(words));
    for (const group of groups) {
        const items = [...group.items].sort((a, b) => a.x - b.x);
        const merged = [];
        for (const item of items) {
            const previous = merged.at(-1);
            const pair = previous && previous.text + ' ' + item.text;
            if (previous && /^(?:unit price|line total|net amount|(?:dis|disc|discount) (?:amt|amount|%)|(?:item|stock|product) code)$/i.test(pair)
                && item.x - previous.x - previous.width <= previous.width / 2) {
                previous.text = pair;
            } else merged.push(item);
        }
        group.items = merged;
    }
    const header = layoutTableHeader(groups);
    if (!header) return [];
    // Allow small left-bearing shifts without moving a number between rows.
    const columns = Object.values(header.columns).sort((a, b) => a - b);
    return groups.flatMap((group) => group.items.map((item) => ({
        ...item, x: columns.find((start) => Math.abs(item.x - start) <= 5) ?? item.x,
    })));
}

function parseDocumentPageItems(page, documentHeader) {
    const words = page.words || [];
    const layoutItems = parseLayoutLineItems(page.layout?.length ? page.layout : rasterTable(words), words);
    const lines = page.text.split('\n').map(normalizeText).filter(Boolean);
    const header = findTableHeader(lines)
        || (documentHeader && { ...documentHeader, index: -1, delimited: false });
    const textRows = parseLineItems(lines, words, header);
    const items = layoutItems.length && (page.layout?.length || layoutItems.length >= textRows.length) ? layoutItems : textRows;
    return items.map((item) => ({ ...item, sourcePage: page.number }));
}

export function parseInvoiceOcr(result) {
    const layoutItems = Array.isArray(result?.layoutItems) ? result.layoutItems : [];
    const layoutGroups = groupLayoutItems(normalizedLayoutItems(layoutItems));
    const layoutHeader = parseLayoutHeader(layoutItems, layoutGroups);
    const rawText = String(result?.text || pdfTextFromLayout(layoutItems) || '').replace(/\r/g, '');
    const lines = rawText.split('\n').map(normalizeText).filter(Boolean);
    const words = Array.isArray(result?.words) ? result.words : [];
    const tableHeader = findTableHeader(lines);
    const ocrText = String(result?.ocrText || (!layoutItems.length ? rawText : '')).replace(/\r/g, '');
    const ocrLines = ocrText.split('\n').map(normalizeText).filter(Boolean);
    const invoice = invoiceNumberField(lines)
        || valueForLabel(lines, String.raw`(?:supplier\s+)?invoice(?!\s+date\b)(?:\s+(?:number|no\.?|#))?`);
    const po = identifierForLabel(lines, String.raw`(?:purchase\s+(?:order|reference)|p\.?\s*o\.?)(?:\s+(?:number|no\.?|#))?`);
    const date = valueForLabel(lines, String.raw`(?:invoice\s+date|date)`);
    const dueDate = valueForLabel(lines, String.raw`(?:(?:invoice\s+)?due\s+date|payment\s+due(?:\s+date)?|payable\s+by)`);
    const reference = identifierForLabel(lines, String.raw`(?:supplier\s+)?(?:reference|ref\.?)(?:\s+(?:number|no\.?|#))?`);
    const deliveryNote = layoutHeader.deliveryNoteNumber
        ? { value: layoutHeader.deliveryNoteNumber.match(/^[A-Z0-9][A-Z0-9._/-]*/i)?.[0] || layoutHeader.deliveryNoteNumber }
        : identifierForLabel(lines, String.raw`(?:delivery|dispatch)\s+note(?:\s+(?:number|no\.?|#))?`);
    const supplierLabel = valueForLabel(lines, String.raw`(?:(?:supplier|vendor)(?!\s+(?:invoice|code|id|number|no\.?|phone|telephone|email|address|contact)\b)(?:\s+name)?|sold\s+by|from)`);
    const supplierCode = layoutHeader.supplierCode
        ? { value: layoutHeader.supplierCode }
        : identifierForLabel(lines, String.raw`(?:supplier|vendor)\s+(?:code|id|number|no\.?)`);
    const supplierAddressField = valueForLabel(lines, String.raw`(?:(?:supplier|vendor)\s+)?(?:address|street|location)`);
    const supplierVatNumberField = valueForLabel(lines, String.raw`(?:vat|tax)\s+(?:registration|reg\.?|identification)\s*(?:number|no\.?|id)`);
    const paymentTermsField = valueForLabel(lines, String.raw`payment\s+terms?`);
    const customerLabel = layoutHeader.customerName
        ? { value: layoutHeader.customerName }
        : valueForLabel(lines, String.raw`(?:(?:customer)(?!\s+(?:code|id|phone|telephone|email|address|contact)\b)(?:\s+name)?|bill\s+to(?!\s+(?:address|phone|email)\b)|ship\s+to(?!\s+(?:address|phone|email)\b)|sold\s+to|consignee)`);
    const customerCode = layoutHeader.customerCode
        ? { value: layoutHeader.customerCode }
        : identifierForLabel(lines, String.raw`customer\s+(?:code|id|number|no\.?)`);
    const supplier = layoutHeader.supplierName
        ? { value: layoutHeader.supplierName, line: layoutHeader.supplierName, layout: true }
        : supplierLabel || (() => {
        const headingLines = lines.slice(0, Math.min(lines.length, tableHeader?.index ?? 8));
        const header = headingLines.find((line) =>
            !classifyInvoiceHeading([line]) && !/\b(?:invoice|delivery note|quotation|receipt|sales order|delivered on)\b/i.test(line)
            && !/^(?:total(?:\s+line)?\s+(?:discounts?|tax|vat|charges?)|line discounts?|net payable|balance due|total payable)\b/i.test(line)
            && !/\b(?:description|qty|quantity|rate|amount|unit price|code|subtotal|grand total)\b/i.test(line)
            && /[A-Za-z]{3}/.test(line)
            && !/^(?:supplier|vendor|invoice|date|bill\s+to|customer|ship\s+to|sold\s+to|consignee|page|tel|telephone|phone|mobile|email|e-mail|address|purchase\s+order|po\b|currency)\b/i.test(line));
        return header ? { value: header, line: header } : null;
    })();

    const customerStart = lines.findIndex((line) => /^\s*(?:bill\s+to|customer|ship\s+to|sold\s+to|consignee)\b/i.test(line));
    const supplierSectionEnd = [customerStart, tableHeader?.index]
        .filter((index) => index !== undefined && index >= 0)
        .reduce((end, index) => Math.min(end, index), lines.length);
    const supplierLines = lines.slice(0, supplierSectionEnd);
    const customerLines = customerStart >= 0 ? lines.slice(customerStart, tableHeader?.index ?? lines.length) : [];
    const supplierPhoneField = valueForLabel(supplierLines, String.raw`(?:(?:supplier|vendor)\s+)?(?:telephone|tel\.?|phone|mobile)`);
    const customerPhoneField = valueForLabel(customerLines, String.raw`(?:(?:customer)\s+)?(?:telephone|tel\.?|phone|mobile)`);
    const supplierEmailField = valueForLabel(supplierLines, String.raw`(?:(?:supplier|vendor)\s+)?e?-?mail`);
    const customerEmailField = valueForLabel(customerLines, String.raw`(?:(?:customer)\s+)?e?-?mail`);
    const customerAddressField = valueForLabel(customerLines, String.raw`(?:(?:customer)\s+)?(?:address|street|location)`);
    const phoneFrom = (field) => field?.value.match(/\+?\d[\d\s()./-]*\d/)?.[0]?.trim() || null;
    const emailFrom = (field) => field?.value.match(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i)?.[0] || null;
    const supplierPhone = layoutHeader.supplierPhone || phoneFrom(supplierPhoneField) || phoneFromText(supplierLines.join(' '));
    const customerPhone = layoutHeader.customerPhone || phoneFrom(customerPhoneField);
    const supplierEmail = layoutHeader.supplierEmail || emailFrom(supplierEmailField) || emailFrom({ value: supplierLines.join(' ') });
    const customerEmail = layoutHeader.customerEmail || emailFrom(customerEmailField) || emailFrom({ value: customerLines.join(' ') });
    const subtotal = amountField(lines, String.raw`sub[\s-]?total`);
    const extractedDiscount = amountField(lines, String.raw`(?:(?:invoice(?:-level)?|total)\s+)?discount`);
    const discount = {
        ...extractedDiscount,
        sourceValue: extractedDiscount.value,
        value: extractedDiscount.value === null ? null : Math.abs(extractedDiscount.value),
    };
    const totalTax = amountField(lines, String.raw`total\s+(?:vat|gst|tax)(?:\s+amount)?`);
    const tax = totalTax.value === null ? amountField(lines, String.raw`(?:sales\s+)?(?:vat|gst|tax)(?:\s+amount)?`) : totalTax;
    const extractedCharges = amountField(lines, String.raw`(?:additional(?:\s+(?:shipping|freight|delivery|other))?|shipping|freight|delivery|other)\s+charges?`);
    const charges = {
        ...extractedCharges,
        sourceValue: extractedCharges.value,
        value: extractedCharges.value,
    };
    const labeledGrandTotal = amountField(lines, String.raw`(?:grand\s+total|invoice\s+total|total\s+due|amount\s+due)`);
    const grandTotal = labeledGrandTotal.value === null
        ? amountField(lines.filter((line) => /^total\s*[:=-]?\s*(?:[A-Z]{3}\s+|Rs\.?\s*)?[\d(]/i.test(line)), 'total')
        : labeledGrandTotal;
    const lineDiscountSummary = amountField(lines, String.raw`(?:(?:total\s+)?line\s+discounts?)`);
    const rounding = amountField(lines, String.raw`round(?:ing|\s+off)(?:\s+adjustment)?`);
    const amountPaid = amountField(lines, String.raw`(?:amount\s+)?paid`);
    const balance = amountField(lines, String.raw`(?:outstanding\s+)?balance(?:\s+due)?`);
    let items;
    if (Array.isArray(result?.documentPages)) {
        items = result.documentPages.flatMap((page) => parseDocumentPageItems(page, tableHeader));
    } else {
        const layoutRows = parseLayoutLineItems(layoutItems, words);
        const textRows = layoutItems.length && layoutRows.length ? [] : parseLineItems(lines, words, tableHeader);
        const ocrItems = layoutRows.length ? parseLineItems(ocrLines, words, findTableHeader(ocrLines)) : [];
        items = [...layoutRows, ...textRows, ...ocrItems];
    }
    const symbols = [
        ['LKR', /\bLKR\b/i], ['Rs.', /\bRs\.?\b/i], ['USD', /\bUSD\b/i], ['EUR', /\bEUR\b/i],
        ['GBP', /\bGBP\b/i], ['$', /\$/], ['€', /€/], ['£', /£/], ['₹', /₹/],
    ];
    const currency = symbols.find(([, pattern]) => pattern.test(rawText))?.[0] || null;
    const confidence = {
        supplier: confidenceFor(supplier?.value, words),
        supplierCode: confidenceFor(supplierCode?.value, words),
        supplierAddress: confidenceFor(layoutHeader.supplierAddress || supplierAddressField?.value, words),
        supplierVatNumber: confidenceFor(layoutHeader.supplierVatNumber || supplierVatNumberField?.value, words),
        paymentTerms: confidenceFor(layoutHeader.paymentTerms || paymentTermsField?.value, words),
        customer: confidenceFor(customerLabel?.value, words),
        invoiceNumber: confidenceFor(invoice?.value, words),
        invoiceDate: confidenceFor(date?.value, words),
        dueDate: confidenceFor(dueDate?.value, words),
        referenceNumber: confidenceFor(reference?.value, words),
        purchaseOrderNumber: confidenceFor(po?.value, words),
        deliveryNoteNumber: confidenceFor(deliveryNote?.value, words),
        items: items.map((item) => item.confidence),
        grandTotal: grandTotal.line ? lineConfidence(grandTotal.line, words) : null,
    };

    const warnings = [];
    if (!invoice?.value) warnings.push('Invoice number was not confidently identified; enter it manually if present.');
    if (!date?.value || !dateValue(date.value)) warnings.push('Invoice date was not identified in an unambiguous format; verify or enter it manually.');
    if (dueDate && !dateValue(dueDate.value)) warnings.push('Invoice due date was present but could not be parsed; verify it manually.');
    if (dueDate && dateValue(dueDate.value) && date?.value && dateValue(date.value) > dateValue(dueDate.value)) {
        warnings.push('Invoice due date is earlier than the invoice date; verify both dates manually.');
    }
    if (Object.entries(confidence).some(([field, score]) => field !== 'items' && score !== null && score < OCR_REVIEW_THRESHOLD)) {
        warnings.push('One or more invoice header fields have low OCR confidence and need verification.');
    }
    if (subtotal.value === null) warnings.push('Subtotal was not identified; verify it against the invoice.');
    if (!supplierLabel && supplier && !supplier.layout) warnings.push('Supplier name was inferred from the invoice heading. Verify it against the POS supplier list.');
    if (discount.sourceValue !== null && discount.sourceValue < 0) {
        warnings.push('The invoice shows a signed discount. Its magnitude is used for reconciliation; confirm the original sign and amount.');
    }
    if (!extractedCharges.line) warnings.push('Additional charges were not detected; leave unavailable until the document or user confirms zero.');
    if (!items.length) warnings.push('No line items could be parsed. Add each item manually in the GRN.');
    if (items.some((item) => item.confidence !== null && item.confidence < OCR_REVIEW_THRESHOLD)) warnings.push('One or more line items have low OCR confidence and need verification.');
    if (items.some((item) => item.needsReview)) warnings.push('One or more line items contain inferred columns or values that do not reconcile. Verify quantities and prices manually.');
    if (items.some((item) => item.ambiguousColumns)) warnings.push('One or more item lines contain extra numeric columns without a recognizable table header. Verify quantities and prices manually.');

    const itemTotal = items.reduce((sum, item) => sum + (item.lineTotal ?? 0), 0);
    if (subtotal.value !== null && items.length && Math.abs(itemTotal - subtotal.value) > 0.02) {
        warnings.push('The sum of extracted line totals does not equal the extracted subtotal.');
    }
    if (grandTotal.value !== null && subtotal.value !== null && discount.value !== null
        && tax.value !== null && charges.value !== null) {
        const calculated = subtotal.value - discount.value + tax.value + charges.value;
        if (Math.abs(calculated - grandTotal.value) > 0.02) warnings.push('Subtotal, discount, tax and charges do not reconcile to the extracted grand total.');
    }

    const document = classifyInvoiceHeading(lines);
    const documentHold = supplierDocumentHold(document);
    return {
        document,
        unsupported: documentHold ? [documentHold] : [],
        supplierName: supplier?.value || '',
        supplierCode: supplierCode?.value || '',
        supplierAddress: layoutHeader.supplierAddress || supplierAddressField?.value || '',
        supplierPhone,
        supplierEmail,
        customerName: customerLabel?.value || '',
        customerCode: customerCode?.value || '',
        customerAddress: layoutHeader.customerAddress || customerAddressField?.value || '',
        customerPhone,
        customerEmail,
        supplierVatNumber: layoutHeader.supplierVatNumber || supplierVatNumberField?.value || '',
        paymentTerms: layoutHeader.paymentTerms || paymentTermsField?.value || '',
        invoiceNumber: invoice?.value || '',
        invoiceDate: dateValue(date?.value || ''),
        invoiceDateRaw: date?.value || '',
        dueDate: dateValue(dueDate?.value || ''),
        dueDateRaw: dueDate?.value || '',
        referenceNumber: reference?.value || '',
        purchaseOrderNumber: po?.value || '',
        deliveryNoteNumber: deliveryNote?.value || '',
        currency,
        items,
        totals: {
            subtotal: subtotal.value,
            subtotalBasis: /\b(?:gross|before line discounts?)\b/i.test(subtotal.line || '') ? 'gross'
                : /\bafter line discounts?\b/i.test(subtotal.line || '') ? 'net' : null,
            lineDiscountSummary: lineDiscountSummary.value,
            rounding: rounding.value,
            discount: discount.value,
            discountSourceSign: discount.sourceValue === null ? null : Math.sign(discount.sourceValue),
            tax: tax.value,
            additionalCharges: charges.value,
            additionalChargesExplicit: Boolean(extractedCharges.line),
            grandTotal: grandTotal.value,
            amountPaid: amountPaid.value,
            outstandingBalance: balance.value,
            raw: {
                subtotal: subtotal.raw,
                discount: discount.raw,
                tax: tax.raw,
                additionalCharges: charges.raw,
                grandTotal: grandTotal.raw,
                amountPaid: amountPaid.raw,
                outstandingBalance: balance.raw,
            },
            extracted: {
                discount: discount.sourceValue,
                additionalCharges: charges.sourceValue,
            },
        },
        confidence,
        warnings,
        rawText,
    };
}

export { toAmount };
