import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { VSelect } from 'vuetify/components';
import DepotYearArchive from '../../../resources/js/DepotYearArchive.vue';
import App from '../../../resources/js/App.vue';
import { createStocksVuetify } from '../../../resources/js/plugins/vuetify';

const mountedWrappers = new Set();

function jsonResponse(data) {
    return {
        ok: true,
        status: 200,
        json: () => Promise.resolve(data),
    };
}

function failedJsonResponse(data = {}, status = 500) {
    return {
        ok: false,
        status,
        json: () => Promise.resolve(data),
    };
}

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((resolvePromise, rejectPromise) => {
        resolve = resolvePromise;
        reject = rejectPromise;
    });

    return { promise, resolve, reject };
}

function mountArchive() {
    const wrapper = mount(DepotYearArchive, {
        attachTo: document.body,
        global: {
            plugins: [createPinia(), createStocksVuetify()],
        },
    });

    mountedWrappers.add(wrapper);

    return wrapper;
}

function mountApp() {
    const wrapper = mount(App, {
        attachTo: document.body,
        global: {
            plugins: [createPinia(), createStocksVuetify()],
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
});

function makeSnapshot(overrides = {}) {
    return {
        opening: {
            value: '10000.00',
            cash: '500.00',
            date: '2025-01-01',
            positions: [],
        },
        closing: {
            value: '11000.00',
            cash: '700.00',
            date: '2025-12-31',
            positions: [
                {
                    name: 'Beispiel AG',
                    symbol: 'BSP',
                    currency: 'EUR',
                    pieces: '12.5000',
                    price: '80.00',
                    price_at: '2025-12-30T15:30:00+00:00',
                    source_markers: ['EODHD'],
                    fetched_at: '2025-12-30T16:00:00+00:00',
                },
            ],
        },
        result_amount: '1000.00',
        result_percent: '10.00',
        flows: {
            deposits: '200.00',
            withdrawals: '50.00',
            net: '150.00',
            dividends: '80.00',
            interest: '2.50',
            fees: '12.00',
            taxes: '20.00',
            broker_bonus: '10.00',
        },
        months: [
            { date: '2025-01-31', value: '10200.00' },
        ],
        transactions: [
            { id: 11, date: '2025-03-10', type: 'deposit', symbol: null, pieces: null, amount: '200.00', cash_delta: '200.00' },
        ],
        issues: [],
        method: 'archiv-snapshot-v1',
        ...overrides,
    };
}

function archiveListPayload({ canManage = false, depots = null } = {}) {
    return {
        depots: depots ?? [
            { id: 7, name: 'Depot Alpha', is_active: true },
            { id: 9, name: 'Depot Altbestand', is_active: false },
        ],
        current_year: 2026,
        can_manage: canManage,
    };
}

function yearsPayload(years = null) {
    return {
        years: years ?? [
            { year: 2026, status: 'current', retroactive: false, partial: false, latest_revision: null },
            { year: 2025, status: 'closed', retroactive: false, partial: false, latest_revision: 3 },
            { year: 2024, status: 'available', retroactive: true, partial: true, latest_revision: 1 },
        ],
    };
}

function detailPayload(overrides = {}) {
    const revision3Snapshot = makeSnapshot({
        closing: { ...makeSnapshot().closing, value: '12345.00' },
        result_amount: '2345.00',
    });
    const revision2Snapshot = makeSnapshot({
        closing: { ...makeSnapshot().closing, value: '11500.00' },
        result_amount: '1500.00',
    });
    const revision1Snapshot = makeSnapshot({
        closing: { ...makeSnapshot().closing, value: '10000.00' },
        result_amount: '0.00',
    });
    const proposalSnapshot = makeSnapshot({
        closing: { ...makeSnapshot().closing, value: '13000.00' },
        result_amount: '3000.00',
    });

    return {
        year: 2025,
        status: 'closed',
        retroactive: false,
        partial: false,
        review_suggested: false,
        revisions: [
            { revision: 3, approved_at: '2026-03-01T10:00:00+00:00', approved_by: 'Sol', reason: 'Jahresfreigabe', snapshot: revision3Snapshot },
            { revision: 2, approved_at: '2026-02-01T10:00:00+00:00', approved_by: 'Sol', reason: 'Zwischenstand', snapshot: revision2Snapshot },
            { revision: 1, approved_at: '2026-01-10T10:00:00+00:00', approved_by: null, reason: null, snapshot: revision1Snapshot },
        ],
        proposal: {
            id: 55,
            reason: 'Nachträgliche Gebühr',
            created_at: '2026-03-05T09:00:00+00:00',
            snapshot: proposalSnapshot,
        },
        ...overrides,
    };
}

function defaultFetchMock(detailOverridesByYear = {}, options = {}) {
    return vi.fn((path, requestOptions = {}) => {
        if (options.handler) {
            const custom = options.handler(path, requestOptions);

            if (custom !== undefined) {
                return custom;
            }
        }

        if (path === '/admin/depot-year-archive') {
            return Promise.resolve(jsonResponse(archiveListPayload(options.archive ?? {})));
        }

        if (path === '/admin/depot-year-archive/7' || path === '/admin/depot-year-archive/9') {
            return Promise.resolve(jsonResponse(yearsPayload(options.years)));
        }

        const detailMatch = path.match(/^\/admin\/depot-year-archive\/(\d+)\/(\d+)$/);

        if (detailMatch && (!requestOptions.method || requestOptions.method === 'GET')) {
            const year = Number(detailMatch[2]);
            const payload = detailOverridesByYear[year] ?? detailPayload({ year });

            return Promise.resolve(jsonResponse(payload));
        }

        return Promise.reject(new Error(`Unexpected request: ${requestOptions.method ?? 'GET'} ${path}`));
    });
}

function selectByLabel(wrapper, label) {
    return wrapper.findAllComponents(VSelect).find((select) => select.props('label') === label);
}

function findButton(wrapper, label) {
    return wrapper.findAll('button').find((button) => button.text().includes(label));
}

function metricValue(wrapper, label) {
    const metric = wrapper.findAll('.archive-metric').find((entry) => entry.find('dt').text() === label);

    return metric?.find('dd').text() ?? null;
}

async function openPanel(wrapper, labelPart) {
    const panel = wrapper.findAll('.v-expansion-panel-title').find((entry) => entry.text().includes(labelPart));

    expect(panel).toBeDefined();
    await panel.trigger('click');
    await flushPromises();
}

describe('DepotYearArchive', () => {
    it('loads the newest past year and shows the latest published revision read-only by default, not the proposal', async () => {
        const fetchMock = defaultFetchMock();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        expect(wrapper.find('h2').text()).toBe('Jahresarchiv');
        expect(wrapper.text()).toContain('Schreibgeschützte Jahresabschlüsse');
        expect(fetchMock).toHaveBeenCalledWith('/admin/depot-year-archive/7/2025', expect.anything());
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/2026'))).toBe(false);
        expect(fetchMock.mock.calls.some(([path]) => String(path).includes('/admin/depot-transactions'))).toBe(false);
        expect(fetchMock.mock.calls.every(([, requestOptions]) => (requestOptions?.method ?? 'GET') === 'GET')).toBe(true);

        expect(metricValue(wrapper, 'Schlusswert')).toContain('12,345.00');
        expect(metricValue(wrapper, 'Schlusswert')).not.toContain('13,000.00');
        expect(wrapper.text()).toContain('Korrektur offen');
        expect(wrapper.text()).toContain('Abgeschlossen');
        expect(wrapper.text()).toContain('Schreibgeschützt');
        expect(wrapper.text()).not.toContain('Korrektur prüfen');
        expect(findButton(wrapper, 'Vorschlag freigeben')).toBeUndefined();
        expect(findButton(wrapper, 'Neu berechnen')).toBeUndefined();

        expect(wrapper.get('.archive-detail-panels').text()).toContain('Schlusspositionen, Quellen & Abfrage (1)');
        expect(wrapper.get('.archive-detail-panels').text()).toContain('Monatsstände (1)');
        expect(wrapper.get('.archive-detail-panels').text()).toContain('Buchungen (1)');
        expect(wrapper.text()).toContain('ohne Live-Berechnung');
        expect(wrapper.text()).not.toContain('null');
    });

    it('selects an older revision and the proposal explicitly and compares with the previous version', async () => {
        vi.stubGlobal('fetch', defaultFetchMock());
        const wrapper = mountArchive();
        await flushPromises();

        const versionSelect = selectByLabel(wrapper, 'Fassung');
        versionSelect.vm.$emit('update:modelValue', 'revision-2');
        await flushPromises();

        expect(metricValue(wrapper, 'Schlusswert')).toContain('11,500.00');
        expect(wrapper.get('[aria-label="Versionsvergleich"]').text()).toContain('Vergleich: Fassung 2 mit Fassung 1');
        const closingRow = wrapper.get('[aria-label="Versionsvergleich"]').findAll('tbody tr')
            .find((row) => row.text().includes('Schlusswert'));
        expect(closingRow.text()).toContain('10,000.00');
        expect(closingRow.text()).toContain('11,500.00');
        expect(closingRow.text()).toContain('+1,500.00');

        versionSelect.vm.$emit('update:modelValue', 'revision-1');
        await flushPromises();
        expect(metricValue(wrapper, 'Schlusswert')).toContain('10,000.00');
        expect(wrapper.find('[aria-label="Versionsvergleich"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Keine vorige Fassung zum Vergleich vorhanden.');

        versionSelect.vm.$emit('update:modelValue', 'proposal');
        await flushPromises();
        expect(metricValue(wrapper, 'Schlusswert')).toContain('13,000.00');
        expect(wrapper.get('[aria-label="Versionsvergleich"]').text()).toContain('Vergleich: Vorschlag mit Fassung 3');

        expect(wrapper.get('.archive-detail-panels').text()).toContain('Monatsstände (1)');
        const positionPanel = wrapper.findAll('.v-expansion-panel-title')
            .find((panel) => panel.text().includes('Schlusspositionen'));
        await positionPanel.trigger('click');
        await flushPromises();
        expect(wrapper.get('.archive-detail-panels').text()).toContain('Beispiel AG');
        expect(wrapper.get('.archive-detail-panels').text()).toContain('EODHD');
        expect(wrapper.get('.archive-detail-panels').text()).toContain('archiv-snapshot-v1');
    });

    it('renders missing values as a dash and never invents zero values', async () => {
        const sparseSnapshot = makeSnapshot({
            opening: { value: null, cash: null, date: '2025-01-01', positions: [] },
            closing: { ...makeSnapshot().closing, value: null, positions: [] },
            result_amount: null,
            result_percent: null,
            flows: {
                deposits: null,
                withdrawals: null,
                net: null,
                dividends: null,
                interest: null,
                fees: null,
                taxes: null,
                broker_bonus: null,
            },
        });
        const detail = detailPayload({
            revisions: [
                { revision: 1, approved_at: '2026-01-10T10:00:00+00:00', approved_by: null, reason: null, snapshot: sparseSnapshot },
            ],
            proposal: null,
        });
        vi.stubGlobal('fetch', defaultFetchMock({ 2025: detail }));

        const wrapper = mountArchive();
        await flushPromises();

        expect(metricValue(wrapper, 'Anfangswert')).toBe('–');
        expect(metricValue(wrapper, 'Schlusswert')).toBe('–');
        expect(metricValue(wrapper, 'Ergebnis in EUR')).toBe('–');
        expect(metricValue(wrapper, 'Einzahlungen')).toBeNull();

        await openPanel(wrapper, 'Zahlungsflüsse und Kontoguthaben');
        expect(metricValue(wrapper, 'Einzahlungen')).toBe('–');
        expect(metricValue(wrapper, 'Kontoguthaben zu Anfang')).toBe('–');
        expect(wrapper.get('[aria-label="Kennzahlen"]').text()).not.toContain('0.00');
    });

    it('shows retroactive, partial and pending status labels clearly', async () => {
        const pendingDetail = detailPayload({
            status: 'pending',
            retroactive: true,
            partial: true,
            proposal: null,
        });
        vi.stubGlobal('fetch', defaultFetchMock({ 2025: pendingDetail }));

        const wrapper = mountArchive();
        await flushPromises();

        const detailText = wrapper.get('.archive-detail').text();
        expect(detailText).toContain('In Prüfung');
        expect(detailText).toContain('Nachträglich erstellt');
        expect(detailText).toContain('Teiljahr');
    });

    it('requires a trimmed mandatory reason for closed-year prepare and switches to the new proposal', async () => {
        let currentDetail = detailPayload();
        const fetchMock = vi.fn((path, requestOptions = {}) => {
            if (path === '/admin/depot-year-archive/7/2025/prepare' && requestOptions.method === 'POST') {
                currentDetail = detailPayload({
                    revisions: detailPayload().revisions,
                    proposal: {
                        id: 88,
                        reason: 'Korrektur Dividende',
                        created_at: '2026-12-23T10:00:00+00:00',
                        snapshot: makeSnapshot({ closing: { ...makeSnapshot().closing, value: '14000.00' } }),
                    },
                });

                return Promise.resolve(jsonResponse(currentDetail));
            }

            if (path === '/admin/depot-year-archive') {
                return Promise.resolve(jsonResponse(archiveListPayload({ canManage: true })));
            }
            if (path === '/admin/depot-year-archive/7') {
                return Promise.resolve(jsonResponse(yearsPayload()));
            }
            if (path === '/admin/depot-year-archive/7/2025') {
                return Promise.resolve(jsonResponse(currentDetail));
            }

            return Promise.reject(new Error(`Unexpected request: ${path}`));
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        const prepareButton = findButton(wrapper, 'Korrektur prüfen');
        expect(prepareButton).toBeDefined();
        expect(prepareButton.attributes('disabled')).toBeDefined();

        const reasonInput = wrapper.get('.archive-prepare-form input');
        await reasonInput.setValue('   ');
        expect(findButton(wrapper, 'Korrektur prüfen').attributes('disabled')).toBeDefined();
        await findButton(wrapper, 'Korrektur prüfen').trigger('click');
        await flushPromises();
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/prepare'))).toBe(false);

        await reasonInput.setValue('  Korrektur Dividende  ');
        expect(findButton(wrapper, 'Korrektur prüfen').attributes('disabled')).toBeUndefined();
        await findButton(wrapper, 'Korrektur prüfen').trigger('click');
        await flushPromises();

        const prepareCall = fetchMock.mock.calls.find(([path]) => String(path).endsWith('/prepare'));
        expect(prepareCall[1].body).toBe(JSON.stringify({ reason: 'Korrektur Dividende' }));
        expect(metricValue(wrapper, 'Schlusswert')).toContain('14,000.00');
        expect(wrapper.text()).toContain('Bestehende Fassungen bleiben unverändert');
        expect(currentDetail.revisions).toHaveLength(3);
    });

    it('prepares an available year without a reason and posts an empty object body', async () => {
        const availableDetail = detailPayload({
            year: 2024,
            status: 'available',
            retroactive: true,
            partial: true,
            revisions: [],
            proposal: null,
        });
        const fetchMock = vi.fn((path, requestOptions = {}) => {
            if (path === '/admin/depot-year-archive/7/2024/prepare' && requestOptions.method === 'POST') {
                return Promise.resolve(jsonResponse(detailPayload({
                    year: 2024,
                    status: 'pending',
                    revisions: [],
                    proposal: {
                        id: 90,
                        reason: null,
                        created_at: '2026-12-23T10:00:00+00:00',
                        snapshot: makeSnapshot(),
                    },
                })));
            }
            if (path === '/admin/depot-year-archive') {
                return Promise.resolve(jsonResponse(archiveListPayload({ canManage: true })));
            }
            if (path === '/admin/depot-year-archive/7') {
                return Promise.resolve(jsonResponse(yearsPayload()));
            }
            if (path === '/admin/depot-year-archive/7/2024') {
                return Promise.resolve(jsonResponse(availableDetail));
            }
            if (path === '/admin/depot-year-archive/7/2025') {
                return Promise.resolve(jsonResponse(detailPayload()));
            }

            return Promise.reject(new Error(`Unexpected request: ${path}`));
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        selectByLabel(wrapper, 'Jahr').vm.$emit('update:modelValue', 2024);
        await flushPromises();

        const prepareButton = findButton(wrapper, 'Berechnung vorbereiten');
        expect(prepareButton).toBeDefined();
        expect(prepareButton.attributes('disabled')).toBeUndefined();
        await prepareButton.trigger('click');
        await flushPromises();

        const prepareCall = fetchMock.mock.calls.find(([path]) => String(path).endsWith('/2024/prepare'));
        expect(prepareCall[1].body).toBe('{}');
        expect(wrapper.text()).toContain('Abschluss in Prüfung');
        expect(wrapper.text()).not.toContain('Korrektur offen');
        const versionSelect = selectByLabel(wrapper, 'Fassung');
        expect(versionSelect.props('modelValue')).toBe('proposal');
        expect(versionSelect.props('items').map((item) => item.title)).toContain('Vorschlag');
        expect(versionSelect.props('items').map((item) => item.title)).not.toContain('Vorschlag (Korrektur offen)');
    });

    it('confirms approval inline in two stages and selects the newly published revision after success', async () => {
        const approvedSnapshot = makeSnapshot({
            closing: { ...makeSnapshot().closing, value: '13000.00' },
            result_amount: '3000.00',
        });
        const approvedDetail = detailPayload({
            proposal: null,
            revisions: [
                { revision: 4, approved_at: '2026-12-23T11:00:00+00:00', approved_by: 'Sol', reason: 'Nachträgliche Gebühr', snapshot: approvedSnapshot },
                ...detailPayload().revisions,
            ],
        });
        let approved = false;
        const fetchMock = vi.fn((path, requestOptions = {}) => {
            if (path === '/admin/depot-year-archive/7/2025/approve' && requestOptions.method === 'POST') {
                approved = true;

                return Promise.resolve(jsonResponse({ approved: true }));
            }
            if (path === '/admin/depot-year-archive') {
                return Promise.resolve(jsonResponse(archiveListPayload({ canManage: true })));
            }
            if (path === '/admin/depot-year-archive/7') {
                return Promise.resolve(jsonResponse(yearsPayload()));
            }
            if (path === '/admin/depot-year-archive/7/2025') {
                return Promise.resolve(jsonResponse(approved ? approvedDetail : detailPayload()));
            }

            return Promise.reject(new Error(`Unexpected request: ${path}`));
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        expect(metricValue(wrapper, 'Schlusswert')).toContain('12,345.00');
        expect(findButton(wrapper, 'Vorschlag freigeben')).toBeUndefined();
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);
        await wrapper.vm.confirmApproveProposal();
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/approve'))).toBe(false);

        await findButton(wrapper, 'Vorschlag ansehen').trigger('click');
        await flushPromises();
        expect(selectByLabel(wrapper, 'Fassung').props('modelValue')).toBe('proposal');
        expect(findButton(wrapper, 'Vorschlag freigeben')).toBeDefined();
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);

        await findButton(wrapper, 'Vorschlag freigeben').trigger('click');
        await flushPromises();
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/approve'))).toBe(false);
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(true);

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'revision-3');
        await flushPromises();
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);
        expect(findButton(wrapper, 'Vorschlag freigeben')).toBeUndefined();
        await wrapper.vm.confirmApproveProposal();
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/approve'))).toBe(false);

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'proposal');
        await flushPromises();
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);
        await findButton(wrapper, 'Vorschlag freigeben').trigger('click');
        await findButton(wrapper, 'Ja, endgültig freigeben').trigger('click');
        await flushPromises();

        const approveCall = fetchMock.mock.calls.find(([path]) => String(path).endsWith('/approve'));
        expect(approveCall[1].body).toBe(JSON.stringify({ proposal_id: 55 }));
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);
        expect(selectByLabel(wrapper, 'Fassung').props('modelValue')).toBe('revision-4');
        expect(metricValue(wrapper, 'Schlusswert')).toContain('13,000.00');
        expect(wrapper.text()).toContain('Die neue Fassung wurde veröffentlicht');
    });

    it('blocks approval when opening value is missing or proposal issues exist and shows the issues', async () => {
        const blockedProposal = {
            id: 77,
            reason: 'Prüfung nötig',
            created_at: '2026-03-05T09:00:00+00:00',
            snapshot: makeSnapshot({
                opening: { value: null, cash: null, date: '2025-01-01', positions: [] },
                issues: [{ code: 'missing_opening', message: 'Anfangswert konnte nicht sicher ermittelt werden.' }],
            }),
        };
        const fetchMock = defaultFetchMock({
            2025: detailPayload({ proposal: blockedProposal }),
        }, { archive: { canManage: true } });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'proposal');
        await flushPromises();

        const approveButton = findButton(wrapper, 'Vorschlag freigeben');
        expect(approveButton.attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('Anfangswert und Schlusswert müssen vorhanden sein');
        expect(wrapper.text()).toContain('Anfangswert konnte nicht sicher ermittelt werden.');
        await approveButton.trigger('click');
        await flushPromises();
        expect(fetchMock.mock.calls.some(([path]) => String(path).endsWith('/approve'))).toBe(false);
    });

    it('shows approve API errors inline and keeps existing view intact', async () => {
        const fetchMock = defaultFetchMock({}, {
            archive: { canManage: true },
            handler(path, requestOptions) {
                if (path === '/admin/depot-year-archive/7/2025/approve' && requestOptions.method === 'POST') {
                    return Promise.resolve(failedJsonResponse({ message: 'Vorschlag ist nicht mehr aktuell.' }, 409));
                }

                return undefined;
            },
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'proposal');
        await flushPromises();
        await findButton(wrapper, 'Vorschlag freigeben').trigger('click');
        await findButton(wrapper, 'Ja, endgültig freigeben').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('.v-alert').some((alert) => alert.text().includes('Vorschlag ist nicht mehr aktuell.'))).toBe(true);
        expect(metricValue(wrapper, 'Schlusswert')).toContain('13,000.00');
    });

    it('shows loading state, offline error with retry, and recovers from a 404 year detail error', async () => {
        const archiveDeferred = deferred();
        let failArchive = true;
        let failDetail = true;
        const fetchMock = vi.fn((path) => {
            if (path === '/admin/depot-year-archive') {
                if (failArchive) {
                    return archiveDeferred.promise;
                }

                return Promise.resolve(jsonResponse(archiveListPayload()));
            }
            if (path === '/admin/depot-year-archive/7') {
                return Promise.resolve(jsonResponse(yearsPayload()));
            }
            if (path === '/admin/depot-year-archive/7/2025' && failDetail) {
                return Promise.resolve(failedJsonResponse({ message: 'Jahresabschluss nicht gefunden.' }, 404));
            }
            if (path === '/admin/depot-year-archive/7/2025') {
                return Promise.resolve(jsonResponse(detailPayload()));
            }
            if (path === '/admin/depot-year-archive/7/2024') {
                return Promise.resolve(jsonResponse(detailPayload({ year: 2024, status: 'available' })));
            }

            return Promise.reject(new Error(`Unexpected request: ${path}`));
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await wrapper.vm.$nextTick();
        expect(wrapper.get('[role="status"]').text()).toContain('Lade Jahresarchiv');

        failArchive = false;
        archiveDeferred.reject(new TypeError('Failed to fetch'));
        await flushPromises();
        expect(wrapper.get('.v-alert[role="alert"]').exists()).toBe(true);

        await findButton(wrapper, 'Erneut versuchen').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('Jahresabschluss nicht gefunden.');

        failDetail = false;
        selectByLabel(wrapper, 'Jahr').vm.$emit('update:modelValue', 2024);
        await flushPromises();
        expect(wrapper.text()).not.toContain('Jahresabschluss nicht gefunden.');
        expect(wrapper.get('.archive-detail').text()).toContain('Abschluss 2024');
        expect(wrapper.get('.archive-detail').text()).toContain('Verfügbar');
    });

    it('ignores late year-detail and depot-years responses after rapid selection changes', async () => {
        const detail2025 = deferred();
        const detail2024 = deferred();
        const depot7Years = deferred();
        const detail2024ForDepot9 = makeSnapshot({ closing: { ...makeSnapshot().closing, value: '4444.00' } });

        const fetchMock = vi.fn((path) => {
            if (path === '/admin/depot-year-archive') {
                return Promise.resolve(jsonResponse(archiveListPayload()));
            }
            if (path === '/admin/depot-year-archive/7') {
                return depot7Years.promise;
            }
            if (path === '/admin/depot-year-archive/9') {
                return Promise.resolve(jsonResponse({
                    years: [{ year: 2023, status: 'available', retroactive: false, partial: false, latest_revision: 1 }],
                }));
            }
            if (path === '/admin/depot-year-archive/7/2025') {
                return detail2025.promise;
            }
            if (path === '/admin/depot-year-archive/7/2024') {
                return detail2024.promise;
            }
            if (path === '/admin/depot-year-archive/9/2023') {
                return Promise.resolve(jsonResponse(detailPayload({
                    year: 2023,
                    status: 'available',
                    revisions: [{ revision: 1, approved_at: '2024-01-05T10:00:00+00:00', approved_by: null, reason: null, snapshot: detail2024ForDepot9 }],
                    proposal: null,
                })));
            }

            return Promise.reject(new Error(`Unexpected request: ${path}`));
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        depot7Years.resolve(jsonResponse(yearsPayload([
            { year: 2025, status: 'available', retroactive: false, partial: false, latest_revision: 1 },
            { year: 2024, status: 'available', retroactive: false, partial: false, latest_revision: 1 },
        ])));
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledWith('/admin/depot-year-archive/7/2025', expect.anything());

        selectByLabel(wrapper, 'Jahr').vm.$emit('update:modelValue', 2024);
        await flushPromises();

        detail2024.resolve(jsonResponse(detailPayload({
            year: 2024,
            revisions: [{ revision: 1, approved_at: '2025-01-05T10:00:00+00:00', approved_by: null, reason: null, snapshot: makeSnapshot({ closing: { ...makeSnapshot().closing, value: '2222.00' } }) }],
            proposal: null,
        })));
        await flushPromises();

        detail2025.resolve(jsonResponse(detailPayload()));
        await flushPromises();

        expect(wrapper.get('.archive-detail').text()).toContain('Abschluss 2024');
        expect(metricValue(wrapper, 'Schlusswert')).toContain('2,222.00');
        expect(metricValue(wrapper, 'Schlusswert')).not.toContain('12,345.00');

        selectByLabel(wrapper, 'Depot').vm.$emit('update:modelValue', 9);
        await flushPromises();

        expect(selectByLabel(wrapper, 'Depot').props('modelValue')).toBe(9);
        expect(metricValue(wrapper, 'Schlusswert')).toContain('4,444.00');
        expect(wrapper.get('.archive-detail').text()).toContain('Abschluss 2023');
    });

    it('routes current year via open-current only for the active depot and never silently activates an inactive depot', async () => {
        const fetchMock = defaultFetchMock();
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        selectByLabel(wrapper, 'Jahr').vm.$emit('update:modelValue', 2026);
        await flushPromises();

        expect(fetchMock.mock.calls.some(([path]) => path === '/admin/depot-year-archive/7/2026')).toBe(false);
        expect(wrapper.text()).toContain('Laufend');
        const currentButton = findButton(wrapper, 'Aktuelle Auswertung im aktiven Depot');
        expect(currentButton.attributes('disabled')).toBeUndefined();

        await currentButton.trigger('click');
        expect(wrapper.emitted('open-current')).toHaveLength(1);

        selectByLabel(wrapper, 'Depot').vm.$emit('update:modelValue', 9);
        await flushPromises();
        selectByLabel(wrapper, 'Jahr').vm.$emit('update:modelValue', 2026);
        await flushPromises();

        const inactiveCurrentButton = findButton(wrapper, 'Aktuelle Auswertung im aktiven Depot');
        expect(inactiveCurrentButton.attributes('disabled')).toBeDefined();
        await inactiveCurrentButton.trigger('click');
        expect(wrapper.emitted('open-current')).toHaveLength(1);
        expect(fetchMock.mock.calls.every(([, requestOptions]) => (requestOptions?.method ?? 'GET') === 'GET')).toBe(true);
    });

    it('shows no closing view by default when only the current year exists and offers the active depot link', async () => {
        const fetchMock = defaultFetchMock({}, {
            years: [{ year: 2026, status: 'current', retroactive: false, partial: false, latest_revision: null }],
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountArchive();
        await flushPromises();

        expect(selectByLabel(wrapper, 'Jahr').props('modelValue')).toBeNull();
        expect(wrapper.find('.archive-detail').exists()).toBe(false);
        expect(fetchMock.mock.calls.some(([path]) => /^\/admin\/depot-year-archive\/7\/\d+$/.test(String(path)))).toBe(false);
        expect(findButton(wrapper, 'Aktuelle Auswertung im aktiven Depot')).toBeDefined();
    });

    it('shows four core metrics in a mobile-safe grid and moves flows and cash into a collapsible panel', async () => {
        vi.stubGlobal('fetch', defaultFetchMock());
        const wrapper = mountArchive();
        await flushPromises();

        const coreMetrics = wrapper.findAll('.archive-core-metrics > .archive-metric');
        expect(coreMetrics).toHaveLength(4);
        expect(coreMetrics.map((metric) => metric.find('dt').text())).toEqual([
            'Anfangswert',
            'Schlusswert',
            'Ergebnis in EUR',
            'Ergebnis in %',
        ]);
        expect(metricValue(wrapper, 'Einzahlungen')).toBeNull();
        expect(metricValue(wrapper, 'Kontoguthaben zu Anfang')).toBeNull();

        const panelTitles = wrapper.findAll('.archive-detail-panels .v-expansion-panel-title');
        expect(panelTitles[0].text()).toContain('Zahlungsflüsse und Kontoguthaben');
        await panelTitles[0].trigger('click');
        await flushPromises();

        expect(metricValue(wrapper, 'Kontoguthaben zu Anfang')).toBe('500.00 EUR');
        expect(metricValue(wrapper, 'Kontoguthaben zum Ende')).toBe('700.00 EUR');
        expect(metricValue(wrapper, 'Einzahlungen')).toBe('200.00 EUR');
        expect(metricValue(wrapper, 'Broker-Bonusse')).toBe('10.00 EUR');

        expect(wrapper.get('.archive-core-metrics').findAll('.archive-metric')).toHaveLength(4);
    });

    it('renders source_name before markers, Kursdatum, holding_id keys, 8-digit pieces and duplicate issue codes safely', async () => {
        const positionSnapshot = makeSnapshot({
            closing: {
                ...makeSnapshot().closing,
                positions: [
                    {
                        holding_id: 901,
                        name: 'Feinstück AG',
                        symbol: 'FEIN',
                        currency: 'EUR',
                        pieces: '1.23456789',
                        price: '10.00',
                        price_at: '2025-12-31T15:30:00+00:00',
                        source_name: 'Direktbank Quelle',
                        source_markers: ['free'],
                        fetched_at: '2025-12-31T16:00:00+00:00',
                    },
                    {
                        holding_id: 902,
                        name: 'Zweite Position',
                        symbol: 'FEIN',
                        currency: 'EUR',
                        pieces: '0.00000012',
                        price: '20.00',
                        price_at: '2025-12-31T12:00:00+00:00',
                        source_name: null,
                        source_markers: ['EODHD'],
                        fetched_at: '2025-12-31T16:05:00+00:00',
                    },
                ],
            },
            transactions: [
                { id: 1, date: '2025-06-01', type: 'buy', symbol: 'FEIN', pieces: '0.12345678', amount: '12.35', cash_delta: '-12.35' },
            ],
            issues: [
                { code: 'same_code', message: 'Erster Hinweis zum Code.' },
                { code: 'same_code', message: 'Zweiter Hinweis zum selben Code.' },
            ],
        });
        vi.stubGlobal('fetch', defaultFetchMock({
            2025: detailPayload({
                proposal: null,
                revisions: [{ revision: 1, approved_at: '2026-01-10T10:00:00+00:00', approved_by: null, reason: null, snapshot: positionSnapshot }],
            }),
        }));

        const wrapper = mountArchive();
        await flushPromises();

        const issueItems = wrapper.findAll('.archive-issue-list li');
        expect(issueItems).toHaveLength(2);
        expect(issueItems.map((item) => item.text())).toEqual(['Erster Hinweis zum Code.', 'Zweiter Hinweis zum selben Code.']);

        await openPanel(wrapper, 'Schlusspositionen');
        const positionTable = wrapper.get('.archive-detail-panels table');
        expect(positionTable.find('thead').text()).toContain('Kursdatum');
        expect(positionTable.find('thead').text()).not.toContain('Kurszeit');

        const positionRows = positionTable.findAll('tbody tr');
        expect(positionRows).toHaveLength(2);
        expect(positionRows[0].findAll('td')[1].text()).toBe('1.23456789');
        expect(positionRows[0].findAll('td')[3].text()).toBe('31.12.2025');
        expect(positionRows[0].findAll('td')[5].text()).toBe('Direktbank Quelle · free');
        expect(positionRows[1].findAll('td')[1].text()).toBe('0.00000012');
        expect(positionRows[1].findAll('td')[5].text()).toBe('EODHD');

        await openPanel(wrapper, 'Buchungen');
        const transactionTable = wrapper.findAll('.archive-detail-panels table').at(-1);
        expect(transactionTable.find('tbody tr').findAll('td')[3].text()).toBe('0.12345678');
    });

    it('places version metadata on its own row below the version select and resets confirm on version switch', async () => {
        const fetchMock = defaultFetchMock({}, { archive: { canManage: true } });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountArchive();
        await flushPromises();

        const versionBar = wrapper.get('.archive-version-bar');
        const selectWrapper = versionBar.find('.archive-version-select');
        const meta = versionBar.get('.archive-version-meta');
        expect(selectWrapper.element.nextElementSibling).toBe(meta.element);
        expect(meta.text()).toContain('Freigegeben am');
        expect(meta.text()).toContain('Grund: Jahresfreigabe');

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'proposal');
        await flushPromises();
        await findButton(wrapper, 'Vorschlag freigeben').trigger('click');
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(true);

        selectByLabel(wrapper, 'Fassung').vm.$emit('update:modelValue', 'revision-1');
        await flushPromises();
        expect(wrapper.find('[aria-label="Freigabe bestätigen"]').exists()).toBe(false);
    });
});

describe('App integration for year opening status and archive dashboard link', () => {
    function dashboardFetch(sums) {
        return vi.fn((path) => {
            if (path === '/admin/me') {
                return Promise.resolve(jsonResponse({ user: { id: 1, roles: ['admin'] } }));
            }
            if (path === '/admin/depots/active') {
                return Promise.resolve(jsonResponse({ depot: null }));
            }
            if (path === '/admin/dashboard/version') {
                return Promise.resolve(jsonResponse({ current_version: '1.0.0', versions: [] }));
            }
            if (path === '/admin/dashboard/performance') {
                return Promise.resolve(jsonResponse({ days: [], sums }));
            }
            if (path === '/admin/dashboard/precious-metals') {
                return Promise.resolve(jsonResponse({ quotes: {} }));
            }

            return Promise.resolve(jsonResponse({}));
        });
    }

    it('shows pending and provisional year opening notices on the dashboard year card only when applicable', async () => {
        window.history.pushState({}, '', '/admin/dashboard');
        const fetchMock = dashboardFetch([
            { period: 'year', change_amount: '120.00', change_percent: '1.20', opening_status: 'pending', year: 2026 },
        ]);
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mountApp();
        await flushPromises();

        const yearCard = wrapper.findAll('.dashboard-performance-sum-card').find((card) => card.text().includes('Year'));
        expect(yearCard.text()).toContain('Year');
        expect(yearCard.text()).toContain('Startwert in Prüfung');
        expect(yearCard.text()).toContain('2026');
        expect(yearCard.text()).not.toContain('Vorläufiger Startwert');

        wrapper.unmount();
        mountedWrappers.delete(wrapper);

        window.history.pushState({}, '', '/admin/dashboard');
        vi.stubGlobal('fetch', dashboardFetch([
            { period: 'year', change_amount: '120.00', change_percent: '1.20', opening_status: 'provisional' },
        ]));
        const provisionalWrapper = mountApp();
        await flushPromises();

        const provisionalCard = provisionalWrapper.findAll('.dashboard-performance-sum-card')
            .find((card) => card.text().includes('Year'));
        expect(provisionalCard.text()).toContain('Vorläufiger Startwert');
        expect(provisionalCard.text()).not.toContain('Startwert in Prüfung');

        provisionalWrapper.unmount();
        mountedWrappers.delete(provisionalWrapper);

        window.history.pushState({}, '', '/admin/dashboard');
        vi.stubGlobal('fetch', dashboardFetch([
            { period: 'year', change_amount: '120.00', change_percent: '1.20' },
        ]));
        const plainWrapper = mountApp();
        await flushPromises();

        const plainCard = plainWrapper.findAll('.dashboard-performance-sum-card').find((card) => card.text().includes('Year'));
        expect(plainCard.find('.dashboard-year-opening-status').exists()).toBe(false);
        expect(plainCard.text()).toContain('Year');
    });
});

describe('App depot overview year opening status integration', () => {
    function overviewFetch(valuation, series) {
        return vi.fn((path) => {
            if (path === '/admin/me') {
                return Promise.resolve(jsonResponse({ user: { id: 1, roles: ['admin'] } }));
            }
            if (path === '/admin/depots/active') {
                return Promise.resolve(jsonResponse({
                    depot: { id: 1, name: 'Main depot', account_balance: '10500.00', is_active: true },
                }));
            }
            if (path === '/admin/depot-transactions') {
                return Promise.resolve(jsonResponse({
                    transactions: [],
                    depot_holdings: [],
                    depot_valuations: { latest: valuation },
                    depot_performance_series: series,
                }));
            }
            if (String(path).startsWith('/admin/watchlist/holdings')) {
                return Promise.resolve(jsonResponse({ holdings: [] }));
            }

            return Promise.resolve(jsonResponse({}));
        });
    }

    const baseValuation = {
        current_balance: '10500.00',
        cash_balance: '1000.00',
        year_start_balance: '10000.00',
        year_net_capital: '10714.50',
        balance_change_amount: '321.45',
        balance_change_percent: '3.00',
        taxable_stock_gain_amount: '321.45',
        balance_change_amount_source_markers: ['EODHD'],
    };
    const series = [
        { date: '2026-01-01', account_balance: '10000.00', net_external_cash_flow: '0.00' },
        { date: '2026-01-05', account_balance: '10500.00', net_external_cash_flow: '0.00' },
    ];

    async function mountOverviewWithValuation(valuationOverrides) {
        window.history.pushState({}, '', '/admin/menu/depot/overview');
        const valuation = { ...baseValuation, ...valuationOverrides };
        vi.stubGlobal('fetch', overviewFetch(valuation, series));
        const wrapper = mountApp();
        await flushPromises();

        return wrapper;
    }

    it('uses valuation amount and capital markers when year_opening_status is provisional and shows the notice', async () => {
        const wrapper = await mountOverviewWithValuation({ year_opening_status: 'provisional' });

        const result = wrapper.vm.depotPerformanceResult();
        expect(result.amount).toBe(321.45);
        expect(result.capital).toBe(10714.5);
        expect(result.source_markers).toContain('EODHD');
        expect(wrapper.vm.formatDepotPerformanceChangePercent()).toBe('+3.00%');
        expect(wrapper.vm.formatDepotPerformanceChangeAmount()).toContain('321.45');

        const yearHeading = wrapper.get('.depot-balance-summary').findAll('h2')
            .find((heading) => heading.text().includes('Aktuelles Jahr'));
        expect(yearHeading.text()).toContain('Aktuelles Jahr');
        expect(yearHeading.text()).toContain('Vorläufiger Startwert');
    });

    it('returns no performance result during pending year opening and never falls back to series or estimate', async () => {
        const wrapper = await mountOverviewWithValuation({ year_opening_status: 'pending' });

        expect(wrapper.vm.depotPerformanceResult()).toBeNull();
        expect(wrapper.vm.formatDepotPerformanceChangePercent()).toBe('-');
        expect(wrapper.vm.formatDepotPerformanceChangeAmount()).toBe('- EUR');

        const yearHeading = wrapper.get('.depot-balance-summary').findAll('h2')
            .find((heading) => heading.text().includes('Aktuelles Jahr'));
        expect(yearHeading.text()).toContain('Startwert in Prüfung');
    });

    it('keeps the legacy series path when year_opening_status is missing or null and shows no extra notice', async () => {
        const wrapper = await mountOverviewWithValuation({ year_opening_status: null });

        const result = wrapper.vm.depotPerformanceResult();
        expect(result.amount).toBe(500);
        expect(result.capital).toBe(10000);

        const yearHeadings = wrapper.get('.depot-balance-summary').findAll('h2').map((heading) => heading.text());
        expect(yearHeadings).toContain('Aktuelles Jahr');
        expect(wrapper.get('.depot-balance-summary').text()).not.toContain('Startwert in Prüfung');
        expect(wrapper.get('.depot-balance-summary').text()).not.toContain('Vorläufiger Startwert');
    });
});
