import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import App from '../../../resources/js/App.vue';
import DashboardBitstamp from '../../../resources/js/DashboardBitstamp.vue';
import { createStocksVuetify } from '../../../resources/js/plugins/vuetify';
import {
    isValidBitstampValueEur,
    isValidDashboardBitstamp,
    parseBitstampFetchedAt,
} from '../../../resources/js/utils/dashboardBitstamp';

const mountedWrappers = new Set();

function mountBitstamp(props = {}) {
    const wrapper = mount(DashboardBitstamp, {
        props,
        global: {
            plugins: [createStocksVuetify()],
        },
    });

    mountedWrappers.add(wrapper);

    return wrapper;
}

function mountApp() {
    const wrapper = mount(App, {
        attachTo: document.body,
        global: {
            plugins: [
                createPinia(),
                createStocksVuetify(),
            ],
        },
    });

    mountedWrappers.add(wrapper);

    return wrapper;
}

afterEach(() => {
    mountedWrappers.forEach((wrapper) => {
        wrapper.unmount();
    });
    mountedWrappers.clear();
    document.body.innerHTML = '';
    window.history.pushState({}, '', '/');
});

function jsonResponse(data) {
    return {
        ok: true,
        status: 200,
        json: () => Promise.resolve(data),
    };
}

function failedJsonResponse(data = {}, options = {}) {
    return {
        ok: false,
        status: options.status ?? 503,
        json: () => Promise.resolve(data),
    };
}

function bitstampPayload(overrides = {}) {
    return {
        bitstamp: {
            value_eur: '123.45',
            fetched_at: '2026-12-23T12:15:30+00:00',
            ...overrides,
        },
    };
}

function preciousMetalsPayload() {
    return {
        quotes: {
            XAU: { price: 4123.456, updated_at: '2026-01-15T12:30:00Z', stale: false },
            XAG: { price: 38.5, updated_at: '2026-07-15T12:05:00Z', stale: false },
        },
    };
}

function stubDashboardFetch(bitstampHandler) {
    const fetchMock = vi.fn((path) => {
        if (path === '/admin/me') {
            return Promise.resolve(jsonResponse({ user: { id: 1, name: 'Admin', roles: ['admin'] } }));
        }
        if (path === '/admin/dashboard/bitstamp') {
            return bitstampHandler();
        }
        if (path === '/admin/dashboard/precious-metals') {
            return Promise.resolve(jsonResponse(preciousMetalsPayload()));
        }
        return Promise.resolve(jsonResponse({}));
    });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

describe('DashboardBitstamp', () => {
    it('renders a quiet Vuetify Bitstamp card with EUR total value and Vienna timestamp without icons or duplicate source', () => {
        const wrapper = mountBitstamp({ bitstamp: bitstampPayload().bitstamp });
        const card = wrapper.getComponent({ name: 'VCard' });

        expect(card.props('flat')).toBe(true);
        expect(card.props('border')).toBe(true);
        expect(card.props('rounded')).toBe('xl');
        expect(card.attributes('aria-label')).toBe('Bitstamp');
        expect(card.attributes('aria-busy')).toBe('false');
        expect(wrapper.get('h2').text()).toBe('Bitstamp');
        expect(wrapper.get('.bitstamp-subtitle').text()).toBe('Gesamtwert von Haupt- und Unterkonto');
        expect(wrapper.text()).not.toContain('Bitcoin');
        expect(wrapper.text()).not.toContain('Quelle:');
        expect(wrapper.text()).not.toContain('Gold-API');
        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.find('.v-icon').exists()).toBe(false);

        expect(wrapper.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');
        expect(wrapper.get('.bitstamp-price').classes()).toContain('tabular-nums');
        expect(wrapper.get('.bitstamp-price').classes()).toContain('font-weight-bold');
        expect(wrapper.get('.bitstamp-price').classes()).toContain('text-alternative-asset-value');
        expect(wrapper.text()).toContain('Abfrage:');
        const time = wrapper.get('time');
        expect(time.attributes('datetime')).toBe('2026-12-23T12:15:30+00:00');
        expect(time.text()).toBe('23.12.2026, 13:15 MEZ');
        expect(wrapper.findAll('time')).toHaveLength(1);
    });

    it('formats summer timestamps in CEST like the precious metals card', () => {
        const wrapper = mountBitstamp({
            bitstamp: { value_eur: '61234.50', fetched_at: '2026-07-15T12:05:00Z' },
        });

        expect(wrapper.get('.bitstamp-price').text()).toBe('61.234,50\u00A0EUR');
        expect(wrapper.get('time').text()).toBe('15.07.2026, 14:05 MESZ');
    });

    it('renders valid negative values and formats exact decimal strings without Number cent rounding', async () => {
        const wrapper = mountBitstamp({
            bitstamp: { value_eur: '-42.75', fetched_at: '2026-12-23T12:15:30+00:00' },
        });

        expect(wrapper.get('.bitstamp-price').text()).toBe('-42,75\u00A0EUR');
        expect(wrapper.text()).not.toContain('Derzeit nicht verfügbar');

        await wrapper.setProps({
            bitstamp: { value_eur: '-9007199254740993.29', fetched_at: '2026-12-23T12:15:30+00:00' },
        });
        expect(wrapper.get('.bitstamp-price').text()).toBe('-9.007.199.254.740.993,29\u00A0EUR');
    });

    it('treats 0.00 as a valid value rather than unavailable or loading', () => {
        const wrapper = mountBitstamp({
            bitstamp: { value_eur: '0.00', fetched_at: '2026-12-23T00:00:00Z' },
        });

        expect(wrapper.get('.bitstamp-price').text()).toBe('0,00\u00A0EUR');
        expect(wrapper.text()).not.toContain('Derzeit nicht verfügbar');
        expect(wrapper.text()).not.toContain('wird geladen');
        expect(wrapper.get('time').attributes('datetime')).toBe('2026-12-23T00:00:00Z');
    });

    it.each([
        { name: 'non-numeric string', bitstamp: { value_eur: 'abc', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'hex string', bitstamp: { value_eur: '0x0', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'hex nonzero', bitstamp: { value_eur: '0x10', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'exponent zero', bitstamp: { value_eur: '0e0', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'exponent nonzero', bitstamp: { value_eur: '1e3', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'number type', bitstamp: { value_eur: 123.45, fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'one decimal place', bitstamp: { value_eur: '61234.5', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'three decimal places', bitstamp: { value_eur: '12.345', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'leading whitespace', bitstamp: { value_eur: ' 12.34', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'explicit plus', bitstamp: { value_eur: '+12.34', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'null value', bitstamp: { value_eur: null, fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'empty string', bitstamp: { value_eur: '', fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'boolean value', bitstamp: { value_eur: false, fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'missing value', bitstamp: { fetched_at: '2026-12-23T12:15:30+00:00' } },
        { name: 'empty payload object', bitstamp: {} },
    ])('never renders an invalid payload as zero or a price ($name)', ({ bitstamp }) => {
        const wrapper = mountBitstamp({ bitstamp, loading: false, error: '' });

        expect(wrapper.find('.bitstamp-price').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('0,00');
        expect(wrapper.text()).toContain('Derzeit nicht verfügbar');
    });

    it.each([
        { name: 'missing timezone', fetched_at: '2026-12-23T12:15:30' },
        { name: 'space separator', fetched_at: '2026-12-23 12:15:30Z' },
        { name: 'offset without colon', fetched_at: '2026-12-23T12:15:30+0000' },
        { name: 'impossible calendar day', fetched_at: '2026-02-30T12:15:30Z' },
        { name: 'impossible hour', fetched_at: '2026-12-23T25:15:30Z' },
        { name: 'date only', fetched_at: '2026-12-23' },
        { name: 'free text', fetched_at: 'not-a-date' },
        { name: 'empty timestamp', fetched_at: '' },
        { name: 'null timestamp', fetched_at: null },
    ])('rejects invalid fetched_at instead of showing an unknown time ($name)', ({ fetched_at }) => {
        const wrapper = mountBitstamp({
            bitstamp: { value_eur: '123.45', fetched_at },
            loading: false,
            error: '',
        });

        expect(wrapper.find('.bitstamp-price').exists()).toBe(false);
        expect(wrapper.find('time').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('unbekannt');
        expect(wrapper.text()).toContain('Derzeit nicht verfügbar');
    });

    it('shows an accessible initial loading state with aria-busy and without zero or unavailable text', async () => {
        const wrapper = mountBitstamp({ bitstamp: null, loading: true });

        expect(wrapper.get('[role="status"]').text()).toBe('Bitstamp-Wert wird geladen …');
        expect(wrapper.get('[role="status"]').attributes('aria-live')).toBe('polite');
        expect(wrapper.getComponent({ name: 'VCard' }).attributes('aria-busy')).toBe('true');
        expect(wrapper.text()).not.toContain('Derzeit nicht verfügbar');
        expect(wrapper.text()).not.toContain('0,00');

        await wrapper.setProps({ loading: false });
        expect(wrapper.text()).toContain('Bitstamp-Wert wird geladen …');
        expect(wrapper.text()).not.toContain('Derzeit nicht verfügbar');
    });

    it('shows unavailable without previous values on initial error and keeps old values on refresh failure', async () => {
        const wrapper = mountBitstamp({ bitstamp: null, loading: false, error: 'HTTP 503' });

        expect(wrapper.get('.bitstamp-unavailable').text()).toBe('Derzeit nicht verfügbar');
        expect(wrapper.text()).not.toContain('0,00');
        expect(wrapper.find('time').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Aktualisierung fehlgeschlagen');

        await wrapper.setProps({ bitstamp: bitstampPayload().bitstamp, error: '', loading: false });
        expect(wrapper.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');

        await wrapper.setProps({ loading: true });
        expect(wrapper.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');
        expect(wrapper.get('time').attributes('datetime')).toBe('2026-12-23T12:15:30+00:00');
        expect(wrapper.getComponent({ name: 'VCard' }).attributes('aria-busy')).toBe('true');

        await wrapper.setProps({ loading: false, error: 'HTTP 503' });
        expect(wrapper.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');
        expect(wrapper.get('time').text()).toBe('23.12.2026, 13:15 MEZ');
        expect(wrapper.get('.bitstamp-error-note').text()).toContain('Aktualisierung fehlgeschlagen');
        expect(wrapper.get('.bitstamp-error-note').text()).toContain('letzte verfügbare Stand');
        expect(wrapper.text()).not.toContain('Derzeit nicht verfügbar');

        await wrapper.setProps({
            bitstamp: { value_eur: '250.00', fetched_at: '2026-12-23T13:00:00+00:00' },
            error: '',
        });
        expect(wrapper.get('.bitstamp-price').text()).toBe('250,00\u00A0EUR');
        expect(wrapper.get('time').text()).toBe('23.12.2026, 14:00 MEZ');
        expect(wrapper.find('.bitstamp-error-note').exists()).toBe(false);
    });
});

describe('DashboardBitstamp App integration', () => {
    it('sits next to precious metals in a responsive grid below performance without card-level margins', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        stubDashboardFetch(() => Promise.resolve(jsonResponse(bitstampPayload())));

        const wrapper = mountApp();
        await flushPromises();

        const grid = wrapper.get('.dashboard-assets-grid');
        expect(grid.classes()).toEqual(expect.arrayContaining([
            'mt-4',
            'grid',
            'grid-cols-1',
            'gap-4',
            'min-[960px]:grid-cols-[2fr_1fr]',
        ]));
        expect(wrapper.get('.dashboard-performance-section').element.nextElementSibling).toBe(grid.element);

        const metalsCard = wrapper.get('.dashboard-precious-metals-card');
        const bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.attributes('aria-label')).toBe('Bitstamp');
        expect(grid.element.children).toHaveLength(2);
        expect(grid.element.children[0]).toBe(metalsCard.element);
        expect(grid.element.children[1]).toBe(bitstampCard.element);
        expect(metalsCard.classes()).not.toContain('mt-4');
        expect(bitstampCard.classes()).not.toContain('mt-4');
    });

    it('loads initially without blocking precious metals or the rest of the dashboard', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        let resolveBitstamp;
        const pendingBitstamp = new Promise((resolve) => {
            resolveBitstamp = resolve;
        });
        let bitstampCalls = 0;
        const fetchMock = stubDashboardFetch(() => {
            bitstampCalls += 1;
            return pendingBitstamp;
        });

        const wrapper = mountApp();
        await flushPromises();

        expect(bitstampCalls).toBe(1);
        expect(fetchMock.mock.calls.filter(([path]) => path === '/admin/dashboard/bitstamp')).toHaveLength(1);
        expect(fetchMock.mock.calls.filter(([path]) => path === '/admin/dashboard/precious-metals')).toHaveLength(1);
        expect(wrapper.get('.dashboard-precious-metals-card').text()).toContain('4.123,46\u00A0EUR');
        expect(wrapper.get('[aria-label="Programmversion"]').text()).toContain('Aktuelle Version');
        const loadingBitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(loadingBitstampCard.text()).toContain('Bitstamp-Wert wird geladen …');
        expect(loadingBitstampCard.attributes('aria-busy')).toBe('true');

        resolveBitstamp(jsonResponse(bitstampPayload({ value_eur: '98765.43' })));
        await flushPromises();

        const loadedBitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(loadedBitstampCard.get('.bitstamp-price').text()).toBe('98.765,43\u00A0EUR');
        expect(loadedBitstampCard.text()).toContain('Gesamtwert von Haupt- und Unterkonto');
        expect(loadedBitstampCard.text()).not.toContain('Bitcoin');
        expect(loadedBitstampCard.attributes('aria-busy')).toBe('false');
    });

    it('handles 503 independently from precious metals without showing a fake zero value', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        stubDashboardFetch(() => Promise.resolve(failedJsonResponse({ message: 'Bitstamp down' }, { status: 503 })));

        const wrapper = mountApp();
        await flushPromises();

        const bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.text()).toContain('Derzeit nicht verfügbar');
        expect(bitstampCard.text()).not.toContain('0,00');
        expect(bitstampCard.find('.bitstamp-price').exists()).toBe(false);
        expect(bitstampCard.find('time').exists()).toBe(false);
        expect(wrapper.get('.dashboard-precious-metals-card').text()).toContain('4.123,46\u00A0EUR');
        expect(wrapper.get('.dashboard-precious-metals-card').text()).not.toContain('Aktualisierung fehlgeschlagen');
    });

    it('reloads via global dashboard refresh, retains old value on failure and recovers cleanly', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        let bitstampCalls = 0;
        let bitstampResponse = () => jsonResponse(bitstampPayload());
        stubDashboardFetch(() => {
            bitstampCalls += 1;
            return Promise.resolve(bitstampResponse());
        });

        const wrapper = mountApp();
        await flushPromises();
        expect(bitstampCalls).toBe(1);
        expect(wrapper.get('.dashboard-bitstamp-card .bitstamp-price').text()).toBe('123,45\u00A0EUR');

        bitstampResponse = () => failedJsonResponse({ message: 'Service unavailable' }, { status: 503 });
        await wrapper.get('[aria-label="Reload dashboard data"]').trigger('click');
        await flushPromises();

        expect(bitstampCalls).toBe(2);
        let bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');
        expect(bitstampCard.get('time').attributes('datetime')).toBe('2026-12-23T12:15:30+00:00');
        expect(bitstampCard.text()).toContain('Aktualisierung fehlgeschlagen');
        expect(bitstampCard.text()).not.toContain('Derzeit nicht verfügbar');
        expect(wrapper.get('.dashboard-precious-metals-card').text()).not.toContain('Aktualisierung fehlgeschlagen');

        const invalidResponses = [
            { value_eur: '0x0', fetched_at: '2026-12-23T13:00:00+00:00' },
            { value_eur: '0e0', fetched_at: '2026-12-23T13:00:00+00:00' },
            { value_eur: '-42.5', fetched_at: '2026-12-23T13:00:00+00:00' },
            { value_eur: '-42.50', fetched_at: '2026-12-23T13:00:00' },
        ];
        for (const invalidBitstamp of invalidResponses) {
            bitstampResponse = () => jsonResponse({ bitstamp: invalidBitstamp });
            await wrapper.vm.loadDashboardBitstamp();
            await flushPromises();
            bitstampCard = wrapper.get('.dashboard-bitstamp-card');
            expect(bitstampCard.get('.bitstamp-price').text()).toBe('123,45\u00A0EUR');
            expect(bitstampCard.get('time').attributes('datetime')).toBe('2026-12-23T12:15:30+00:00');
            expect(bitstampCard.text()).toContain('Aktualisierung fehlgeschlagen');
            expect(bitstampCard.text()).not.toContain('unbekannt');
        }

        bitstampResponse = () => jsonResponse(bitstampPayload({ value_eur: '-42.50' }));
        await wrapper.vm.loadDashboardBitstamp();
        await flushPromises();
        bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.get('.bitstamp-price').text()).toBe('-42,50\u00A0EUR');
        expect(bitstampCard.get('time').text()).toBe('23.12.2026, 13:15 MEZ');
        expect(bitstampCard.text()).not.toContain('Aktualisierung fehlgeschlagen');

        bitstampResponse = () => failedJsonResponse({ message: 'Service unavailable' }, { status: 503 });
        await wrapper.vm.loadDashboardBitstamp();
        await flushPromises();
        bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.get('.bitstamp-price').text()).toBe('-42,50\u00A0EUR');
        expect(bitstampCard.text()).toContain('Aktualisierung fehlgeschlagen');

        bitstampResponse = () => jsonResponse(bitstampPayload({ value_eur: '0.00' }));
        await wrapper.get('[aria-label="Reload dashboard data"]').trigger('click');
        await flushPromises();
        bitstampCard = wrapper.get('.dashboard-bitstamp-card');
        expect(bitstampCard.get('.bitstamp-price').text()).toBe('0,00\u00A0EUR');
        expect(bitstampCard.text()).not.toContain('Aktualisierung fehlgeschlagen');
    });

    it('deduplicates overlapping bitstamp loads and does not add a card button or timer', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        vi.useFakeTimers();
        try {
            let bitstampCalls = 0;
            let resolveReload;
            stubDashboardFetch(() => {
                bitstampCalls += 1;
                if (bitstampCalls === 1) {
                    return Promise.resolve(jsonResponse(bitstampPayload()));
                }
                return new Promise((resolve) => {
                    resolveReload = resolve;
                });
            });

            const wrapper = mountApp();
            await flushPromises();
            expect(bitstampCalls).toBe(1);

            const firstReload = wrapper.vm.loadDashboardBitstamp();
            const secondReload = wrapper.vm.loadDashboardBitstamp();
            await flushPromises();
            expect(bitstampCalls).toBe(2);

            resolveReload(jsonResponse(bitstampPayload({ value_eur: '321.10' })));
            await Promise.all([firstReload, secondReload]);
            await flushPromises();
            expect(wrapper.get('.dashboard-bitstamp-card .bitstamp-price').text()).toBe('321,10\u00A0EUR');

            await vi.advanceTimersByTimeAsync(120000);
            expect(bitstampCalls).toBe(2);
            expect(wrapper.get('.dashboard-bitstamp-card').find('button').exists()).toBe(false);
        } finally {
            vi.useRealTimers();
        }
    });

    it('loads only on dashboard navigation and initial dashboard route, not on other sections', async () => {
        window.history.pushState({}, '', '/admin/profile');
        let bitstampCalls = 0;
        const fetchMock = stubDashboardFetch(() => {
            bitstampCalls += 1;
            return Promise.resolve(jsonResponse(bitstampPayload()));
        });

        const wrapper = mountApp();
        await flushPromises();

        expect(bitstampCalls).toBe(0);
        expect(fetchMock.mock.calls.map(([path]) => path)).not.toContain('/admin/dashboard/bitstamp');
        expect(wrapper.find('.dashboard-bitstamp-card').exists()).toBe(false);

        wrapper.vm.navigateSection('dashboard');
        await flushPromises();
        expect(bitstampCalls).toBe(1);
        expect(wrapper.find('.dashboard-bitstamp-card').exists()).toBe(true);

        wrapper.vm.navigateSection('profile');
        await flushPromises();
        expect(wrapper.find('.dashboard-bitstamp-card').exists()).toBe(false);
        expect(bitstampCalls).toBe(1);

        wrapper.vm.navigateSection('dashboard');
        await flushPromises();
        expect(bitstampCalls).toBe(2);
    });
});

describe('dashboardBitstamp validation utils', () => {
    it('accepts only signed two-decimal strings and parses ISO-8601 timestamps with timezone', () => {
        expect(isValidBitstampValueEur('0.00')).toBe(true);
        expect(isValidBitstampValueEur('-0.00')).toBe(true);
        expect(isValidBitstampValueEur('-123456.78')).toBe(true);
        expect(isValidBitstampValueEur('1.0')).toBe(false);
        expect(isValidBitstampValueEur('1e2')).toBe(false);
        expect(isValidBitstampValueEur('0x1')).toBe(false);
        expect(isValidBitstampValueEur(12.34)).toBe(false);

        expect(parseBitstampFetchedAt('2026-12-23T12:15:30Z')).toBeInstanceOf(Date);
        expect(parseBitstampFetchedAt('2026-12-23T12:15:30.123+02:00')).toBeInstanceOf(Date);
        expect(parseBitstampFetchedAt('2026-12-23T12:15:30')).toBeNull();
        expect(parseBitstampFetchedAt('2026-04-31T12:15:30Z')).toBeNull();

        expect(isValidDashboardBitstamp({
            value_eur: '-5.25',
            fetched_at: '2026-12-23T12:15:30+00:00',
        })).toBe(true);
        expect(isValidDashboardBitstamp({ value_eur: '-5.25', fetched_at: 'invalid' })).toBe(false);
    });
});
