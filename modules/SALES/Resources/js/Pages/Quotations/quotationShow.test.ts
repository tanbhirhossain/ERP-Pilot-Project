import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import QuotationShow from './Show.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({ props: { auth: { user: null }, acl: { permissions: [], roles: [] } } }),
    router: { post: vi.fn(), on: () => () => {}, visit: vi.fn() },
}));

const quotation = (status: string) => ({
    id: 6, quotation_no: 'QT-00006', customer_id: 13, customer: { name: 'Agrabad Retail Point' },
    quotation_date: '2026-12-16', expiry_date: null, currency: 'BDT', subtotal: 2850,
    discount_amount: 0, vat_amount: 0, total_amount: 2850, status,
    notes: null, terms: null, items: [
        { id: 1, product_name: 'Bed Sheet Set — Queen', qty: 3, unit_price: 950, line_total: 2850 },
    ],
});

const opts = (q: ReturnType<typeof quotation>) => ({
    props: { quotation: q },
    global: {
        mocks: { route: () => '#' },
        stubs: {
            AdminLayout: { template: '<main><slot /></main>' },
            PageHeader: { template: '<section><slot name="badge"/><slot name="actions"/><slot/></section>' },
            SearchableSelect: { props: ['modelValue'], template: '<div class="ss" />' },
            Dialog: { props: ['open'], template: '<div v-if="open" class="dlg"><slot /></div>' },
            DialogContent: { template: '<div><slot /></div>' },
            DialogHeader: { template: '<div><slot /></div>' },
            DialogTitle: { template: '<div><slot /></div>' },
            DialogDescription: { template: '<div><slot /></div>' },
            DialogFooter: { template: '<div><slot /></div>' },
        },
    },
});

const labels = (w: ReturnType<typeof mount>) => w.findAll('button').map((b) => b.text().trim()).filter(Boolean);

describe('quotation show — convert availability', () => {
    it('offers Convert to Order on an accepted quotation', () => {
        // The accept dialog promises "It can then be converted to an order" and
        // QuotationService::convert() accepts 'accepted' — the button must not vanish on accept.
        const w = mount(QuotationShow as any, opts(quotation('accepted')) as any);
        expect(labels(w)).toContain('Convert to Order');
        expect(labels(w)).not.toContain('Send');
        expect(labels(w)).not.toContain('Accept');
    });

    it('offers Convert to Order on draft and sent quotations', () => {
        expect(labels(mount(QuotationShow as any, opts(quotation('draft')) as any))).toContain('Convert to Order');
        expect(labels(mount(QuotationShow as any, opts(quotation('sent')) as any))).toContain('Convert to Order');
    });

    it('hides Convert to Order once the quotation is converted', () => {
        expect(labels(mount(QuotationShow as any, opts(quotation('converted')) as any))).not.toContain('Convert to Order');
    });
});
