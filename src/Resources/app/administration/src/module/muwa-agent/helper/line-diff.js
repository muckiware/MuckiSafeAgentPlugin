/**
 * Line diff for the YAML preview of a reopened setup: longest common
 * subsequence over whole lines. Returns the merged sequence as
 * [{ type: 'same' | 'added' | 'removed', text }]. Very large inputs (beyond
 * MAX_CELLS table cells) are not aligned; they come back as "all removed,
 * then all added" so the page never blocks.
 */
const MAX_CELLS = 4000000;

function splitLines(text) {
    if (typeof text !== 'string' || text === '') {
        return [];
    }

    return text.replace(/\n$/, '').split('\n');
}

function lcsTable(a, b) {
    const width = b.length + 1;
    const table = new Uint32Array((a.length + 1) * width);

    for (let i = a.length - 1; i >= 0; i -= 1) {
        for (let j = b.length - 1; j >= 0; j -= 1) {
            table[i * width + j] = a[i] === b[j]
                ? table[(i + 1) * width + j + 1] + 1
                : Math.max(table[(i + 1) * width + j], table[i * width + j + 1]);
        }
    }

    return table;
}

export function lineDiff(oldText, newText) {
    const a = splitLines(oldText);
    const b = splitLines(newText);
    const removed = (text) => ({ type: 'removed', text });
    const added = (text) => ({ type: 'added', text });

    if ((a.length + 1) * (b.length + 1) > MAX_CELLS) {
        return [...a.map(removed), ...b.map(added)];
    }

    const width = b.length + 1;
    const table = lcsTable(a, b);
    const result = [];
    let i = 0;
    let j = 0;

    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            result.push({ type: 'same', text: a[i] });
            i += 1;
            j += 1;
        } else if (table[(i + 1) * width + j] >= table[i * width + j + 1]) {
            result.push(removed(a[i]));
            i += 1;
        } else {
            result.push(added(b[j]));
            j += 1;
        }
    }

    return [...result, ...a.slice(i).map(removed), ...b.slice(j).map(added)];
}
