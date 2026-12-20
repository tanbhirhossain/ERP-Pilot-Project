import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * The bank advice screen formats money in the template. When `money()` was declared
 * `async`, the template got a Promise and Vue rendered "[object Promise]" in the
 * amount column and the footer total — the figures finance checks before the file
 * goes to the bank.
 *
 * A source-level guard: the component is small and the failure is a single keyword,
 * so asserting on the declaration is more honest than mounting the page with half
 * the Inertia plumbing stubbed out.
 */
describe('BankAdviceShow money formatter', () => {
    // vitest runs from the project root; jsdom gives import.meta.url an http scheme, so the
    // component is read by path from the root rather than resolved against the module URL.
    const source = readFileSync(
        resolve(process.cwd(), 'modules/PAYROLL/Resources/js/Pages/Finance/BankAdviceShow.vue'),
        'utf8',
    );

    it('is a plain function, so the template renders a number and not a Promise', () => {
        expect(source).not.toMatch(/async\s+function\s+money\b/);
        expect(source).toMatch(/function\s+money\s*\(/);
    });

    it('formats two decimals for the amount column', () => {
        const body = source.match(/function\s+money\s*\([^)]*\)\s*\{([^}]*)\}/)?.[1] ?? '';
        expect(body).toMatch(/toLocaleString/);
        expect(body).toMatch(/minimumFractionDigits:\s*2/);
    });

    it('uses the formatter both for a line amount and for the footer total', () => {
        expect(source).toMatch(/\{\{money\(it\.net_amount\)\}\}/);
        expect(source).toMatch(/\{\{money\(advice\.total_amount\)\}\}/);
    });
});
