<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { request } from './stores/auth';
import { hasPriceValue } from './utils/numberFormatters';

const emit = defineEmits(['open-current']);

const archive = ref(null);
const archiveLoading = ref(false);
const archiveError = ref('');
const selectedDepotId = ref(null);

const years = ref([]);
const yearsLoading = ref(false);
const yearsError = ref('');
const selectedYear = ref(null);

const detail = ref(null);
const detailLoading = ref(false);
const detailError = ref('');
const selectedVersionKey = ref(null);

const prepareReason = ref('');
const preparing = ref(false);
const approveConfirmOpen = ref(false);
const approving = ref(false);
const actionError = ref('');
const actionMessage = ref('');

let archiveRequestSequence = 0;
let yearsRequestSequence = 0;
let detailRequestSequence = 0;

const statusLabels = {
    current: 'Laufend',
    pending: 'In Prüfung',
    closed: 'Abgeschlossen',
    available: 'Verfügbar',
};

const statusColors = {
    current: 'primary',
    pending: 'warning',
    closed: 'success',
    available: 'info',
};

const transactionTypeLabels = {
    opening_balance: 'Anfangsbestand',
    deposit: 'Einzahlung',
    withdrawal: 'Auszahlung',
    dividend: 'Dividende',
    interest: 'Zinsen',
    fee: 'Gebühr',
    tax: 'Steuer',
    broker_bonus: 'Broker-Bonus',
    buy: 'Kauf',
    sell: 'Verkauf',
};

const canManage = computed(() => archive.value?.can_manage === true);
const depots = computed(() => archive.value?.depots ?? []);
const selectedDepot = computed(() => depots.value.find((depot) => depot.id === selectedDepotId.value) ?? null);
const selectedYearEntry = computed(() => years.value.find((item) => item.year === selectedYear.value) ?? null);
const isCurrentYearSelected = computed(() => selectedYearEntry.value?.status === 'current');
const currentYearEntry = computed(() => years.value.find((item) => item.status === 'current') ?? null);
const canOpenCurrentInActiveDepot = computed(() => selectedDepot.value?.is_active === true);

const depotItems = computed(() => depots.value.map((depot) => ({
    title: depot.name,
    value: depot.id,
})));
const yearItems = computed(() => years.value.map((item) => ({
    title: String(item.year),
    value: item.year,
})));

const sortedRevisions = computed(() => sortRevisions(detail.value?.revisions));
const isInitialProposal = computed(() => Boolean(detail.value?.proposal) && sortedRevisions.value.length === 0);
const versionItems = computed(() => {
    if (!detail.value) {
        return [];
    }

    const items = sortedRevisions.value.map((revision) => ({
        title: `Fassung ${revision.revision} · ${formatDateTime(revision.approved_at)}`,
        value: `revision-${revision.revision}`,
    }));

    if (detail.value.proposal) {
        items.push({
            title: isInitialProposal.value ? 'Vorschlag' : 'Vorschlag (Korrektur offen)',
            value: 'proposal',
        });
    }

    return items;
});
const isProposalSelected = computed(() => selectedVersionKey.value === 'proposal' && Boolean(detail.value?.proposal));
const selectedRevisionNumber = computed(() => {
    if (!selectedVersionKey.value?.startsWith('revision-')) {
        return null;
    }

    return Number(selectedVersionKey.value.slice('revision-'.length));
});
const selectedRevision = computed(() => sortedRevisions.value.find(
    (revision) => revision.revision === selectedRevisionNumber.value,
) ?? null);
const activeSnapshot = computed(() => isProposalSelected.value
    ? detail.value?.proposal?.snapshot ?? null
    : selectedRevision.value?.snapshot ?? null);
const activeIssues = computed(() => Array.isArray(activeSnapshot.value?.issues) ? activeSnapshot.value.issues : []);
const activePositions = computed(() => Array.isArray(activeSnapshot.value?.closing?.positions)
    ? activeSnapshot.value.closing.positions
    : []);
const activeMonths = computed(() => Array.isArray(activeSnapshot.value?.months) ? activeSnapshot.value.months : []);
const activeTransactions = computed(() => Array.isArray(activeSnapshot.value?.transactions)
    ? activeSnapshot.value.transactions
    : []);

const comparisonPreviousRevision = computed(() => {
    const revisions = sortedRevisions.value;

    if (revisions.length === 0 || !activeSnapshot.value) {
        return null;
    }

    if (isProposalSelected.value) {
        return revisions[0];
    }

    const selectedIndex = revisions.findIndex((revision) => revision.revision === selectedRevisionNumber.value);

    if (selectedIndex !== -1) {
        return revisions[selectedIndex + 1] ?? null;
    }

    return revisions.find((revision) => revision.revision < selectedRevisionNumber.value) ?? null;
});
const comparisonLabel = computed(() => {
    const currentLabel = isProposalSelected.value ? 'Vorschlag' : `Fassung ${selectedRevisionNumber.value}`;

    return comparisonPreviousRevision.value
        ? `Vergleich: ${currentLabel} mit Fassung ${comparisonPreviousRevision.value.revision}`
        : currentLabel;
});
const comparisonRows = computed(() => {
    const snapshot = activeSnapshot.value;
    const previousSnapshot = comparisonPreviousRevision.value?.snapshot ?? null;

    if (!snapshot || !previousSnapshot) {
        return [];
    }

    const definitions = [
        { key: 'opening', label: 'Anfangswert', current: snapshot.opening?.value, previous: previousSnapshot.opening?.value, suffix: ' EUR' },
        { key: 'closing', label: 'Schlusswert', current: snapshot.closing?.value, previous: previousSnapshot.closing?.value, suffix: ' EUR' },
        { key: 'result-amount', label: 'Anlageergebnis EUR', current: snapshot.result_amount, previous: previousSnapshot.result_amount, suffix: ' EUR' },
        { key: 'result-percent', label: 'Anlageergebnis %', current: snapshot.result_percent, previous: previousSnapshot.result_percent, suffix: ' %' },
        { key: 'deposits', label: 'Einzahlungen', current: snapshot.flows?.deposits, previous: previousSnapshot.flows?.deposits, suffix: ' EUR' },
        { key: 'withdrawals', label: 'Auszahlungen', current: snapshot.flows?.withdrawals, previous: previousSnapshot.flows?.withdrawals, suffix: ' EUR' },
        { key: 'net-flows', label: 'Saldo Ein-/Auszahlungen', current: snapshot.flows?.net, previous: previousSnapshot.flows?.net, suffix: ' EUR' },
        { key: 'dividends', label: 'Erträge (Dividenden)', current: snapshot.flows?.dividends, previous: previousSnapshot.flows?.dividends, suffix: ' EUR' },
        { key: 'interest', label: 'Zinsen', current: snapshot.flows?.interest, previous: previousSnapshot.flows?.interest, suffix: ' EUR' },
        { key: 'fees', label: 'Gebühren', current: snapshot.flows?.fees, previous: previousSnapshot.flows?.fees, suffix: ' EUR' },
        { key: 'taxes', label: 'Steuern', current: snapshot.flows?.taxes, previous: previousSnapshot.flows?.taxes, suffix: ' EUR' },
        { key: 'bonus', label: 'Broker-Bonusse', current: snapshot.flows?.broker_bonus, previous: previousSnapshot.flows?.broker_bonus, suffix: ' EUR' },
    ];

    return definitions.map((row) => ({
        key: row.key,
        label: row.label,
        current: formatWithSuffix(row.current, row.suffix),
        previous: formatWithSuffix(row.previous, row.suffix),
        delta: formatDelta(row.current, row.previous, row.suffix),
    }));
});

const coreMetricRows = computed(() => {
    const snapshot = activeSnapshot.value;

    if (!snapshot) {
        return [];
    }

    return [
        { key: 'opening', label: 'Anfangswert', value: formatWithSuffix(snapshot.opening?.value, ' EUR'), note: snapshot.opening?.date ? `Stand ${formatDate(snapshot.opening.date)}` : '' },
        { key: 'closing', label: 'Schlusswert', value: formatWithSuffix(snapshot.closing?.value, ' EUR'), note: snapshot.closing?.date ? `Stand ${formatDate(snapshot.closing.date)}` : '' },
        { key: 'result-amount', label: 'Ergebnis in EUR', value: formatWithSuffix(snapshot.result_amount, ' EUR'), note: '' },
        { key: 'result-percent', label: 'Ergebnis in %', value: formatWithSuffix(snapshot.result_percent, ' %'), note: '' },
    ];
});
const flowMetricRows = computed(() => {
    const snapshot = activeSnapshot.value;

    if (!snapshot) {
        return [];
    }

    return [
        { key: 'opening-cash', label: 'Kontoguthaben zu Anfang', value: formatWithSuffix(snapshot.opening?.cash, ' EUR'), note: '' },
        { key: 'closing-cash', label: 'Kontoguthaben zum Ende', value: formatWithSuffix(snapshot.closing?.cash, ' EUR'), note: '' },
        { key: 'deposits', label: 'Einzahlungen', value: formatWithSuffix(snapshot.flows?.deposits, ' EUR'), note: '' },
        { key: 'withdrawals', label: 'Auszahlungen', value: formatWithSuffix(snapshot.flows?.withdrawals, ' EUR'), note: '' },
        { key: 'net-flows', label: 'Saldo Ein-/Auszahlungen', value: formatWithSuffix(snapshot.flows?.net, ' EUR'), note: '' },
        { key: 'dividends', label: 'Erträge (Dividenden)', value: formatWithSuffix(snapshot.flows?.dividends, ' EUR'), note: '' },
        { key: 'interest', label: 'Zinsen', value: formatWithSuffix(snapshot.flows?.interest, ' EUR'), note: '' },
        { key: 'fees', label: 'Gebühren', value: formatWithSuffix(snapshot.flows?.fees, ' EUR'), note: '' },
        { key: 'taxes', label: 'Steuern', value: formatWithSuffix(snapshot.flows?.taxes, ' EUR'), note: '' },
        { key: 'broker-bonus', label: 'Broker-Bonusse', value: formatWithSuffix(snapshot.flows?.broker_bonus, ' EUR'), note: '' },
    ];
});

const canApproveProposal = computed(() => {
    const proposal = detail.value?.proposal;

    if (!proposal) {
        return false;
    }

    const snapshot = proposal.snapshot ?? {};

    return hasPriceValue(snapshot.opening?.value)
        && hasPriceValue(snapshot.closing?.value)
        && Array.isArray(snapshot.issues ?? [])
        && (snapshot.issues ?? []).length === 0;
});
const approveBlockedReason = computed(() => {
    if (!detail.value?.proposal || canApproveProposal.value) {
        return '';
    }

    return 'Freigabe noch nicht möglich: Anfangswert und Schlusswert müssen vorhanden sein und es dürfen keine offenen Prüfpunkte bestehen.';
});
const isClosedDetail = computed(() => detail.value?.status === 'closed');
const prepareButtonLabel = computed(() => {
    if (isClosedDetail.value) {
        return 'Korrektur prüfen';
    }

    return sortedRevisions.value.length > 0 || detail.value?.proposal ? 'Neu berechnen' : 'Berechnung vorbereiten';
});
const isPrepareDisabled = computed(() => {
    if (!canManage.value || preparing.value || approving.value || !detail.value) {
        return true;
    }

    return isClosedDetail.value && prepareReason.value.trim() === '';
});

function sortRevisions(revisions) {
    return Array.isArray(revisions) ? [...revisions].sort((a, b) => b.revision - a.revision) : [];
}

function statusLabel(status) {
    return statusLabels[status] ?? 'Verfügbar';
}

function statusColor(status) {
    return statusColors[status] ?? 'info';
}

function transactionTypeLabel(type) {
    return transactionTypeLabels[type] ?? type ?? '–';
}

function formatDecimal(value, fractionDigits = 2) {
    const number = Number(value);

    return new Intl.NumberFormat('en-US', {
        minimumFractionDigits: fractionDigits,
        maximumFractionDigits: fractionDigits,
    }).format(number);
}

function formatWithSuffix(value, suffix = '') {
    if (!hasPriceValue(value)) {
        return '–';
    }

    const number = Number(value);

    if (!Number.isFinite(number)) {
        return String(value);
    }

    return `${formatDecimal(number, suffix ? 2 : 4)}${suffix}`;
}

function formatPieces(value) {
    if (!hasPriceValue(value)) {
        return '–';
    }

    const number = Number(value);

    if (!Number.isFinite(number)) {
        return String(value);
    }

    return new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 8,
    }).format(number);
}

function formatSourceWithMarkers(position) {
    const sourceName = typeof position.source_name === 'string' ? position.source_name.trim() : '';
    const markers = formatMarkers(position.source_markers);

    if (sourceName && markers !== '–') {
        return `${sourceName} · ${markers}`;
    }

    return sourceName || markers;
}

function formatDelta(current, previous, suffix = '') {
    if (!hasPriceValue(current) || !hasPriceValue(previous)) {
        return '–';
    }

    const currentNumber = Number(current);
    const previousNumber = Number(previous);

    if (!Number.isFinite(currentNumber) || !Number.isFinite(previousNumber)) {
        return '–';
    }

    const rawDifference = currentNumber - previousNumber;
    const difference = Math.abs(rawDifference) < 0.005 ? 0 : rawDifference;
    const sign = difference > 0 ? '+' : '';

    return `${sign}${formatDecimal(difference, 2)}${suffix}`;
}

function formatDate(value) {
    if (!value || typeof value !== 'string' || value.length < 10) {
        return value || '–';
    }

    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}.${month}.${year}`;
}

function formatDateTime(value) {
    if (!value || typeof value !== 'string') {
        return '–';
    }

    if (!value.includes('T')) {
        return formatDate(value);
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('de-DE', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'Europe/Vienna',
    }).format(date);
}

function formatMarkers(markers) {
    if (!Array.isArray(markers) || markers.length === 0) {
        return '–';
    }

    const labels = markers
        .map((marker) => (typeof marker === 'string' ? marker : marker?.label ?? marker?.source ?? marker?.name ?? ''))
        .filter(Boolean);

    return labels.length > 0 ? labels.join(', ') : '–';
}

function formatRequestError(error, fallbackMessage) {
    if (error?.status === 404) {
        return error.message && error.message !== 'The request failed.'
            ? error.message
            : `${fallbackMessage} (nicht gefunden, 404).`;
    }

    return error?.message && error.message !== 'The request failed.'
        ? error.message
        : fallbackMessage;
}

function resolveVersionKey(data, preferredKey = null) {
    const revisions = sortRevisions(data?.revisions);
    const validKeys = revisions.map((revision) => `revision-${revision.revision}`);

    if (data?.proposal) {
        validKeys.push('proposal');
    }

    if (preferredKey && validKeys.includes(preferredKey)) {
        return preferredKey;
    }

    if (revisions.length > 0) {
        return `revision-${revisions[0].revision}`;
    }

    return data?.proposal ? 'proposal' : null;
}

function resetDetailState() {
    detailRequestSequence += 1;
    detail.value = null;
    detailLoading.value = false;
    detailError.value = '';
    selectedVersionKey.value = null;
    actionError.value = '';
    actionMessage.value = '';
    approveConfirmOpen.value = false;
    prepareReason.value = '';
}

async function loadArchive() {
    const sequence = ++archiveRequestSequence;

    archiveLoading.value = true;
    archiveError.value = '';

    try {
        const data = await request('/admin/depot-year-archive');

        if (sequence !== archiveRequestSequence) {
            return;
        }

        archive.value = {
            depots: Array.isArray(data.depots) ? data.depots : [],
            current_year: data.current_year ?? null,
            can_manage: data.can_manage === true,
        };

        const defaultDepot = archive.value.depots.find((depot) => depot.is_active) ?? archive.value.depots[0] ?? null;
        selectedDepotId.value = defaultDepot?.id ?? null;

        if (defaultDepot) {
            await loadYears(defaultDepot.id);
        } else {
            years.value = [];
            yearsRequestSequence += 1;
            resetDetailState();
        }
    } catch (error) {
        if (sequence === archiveRequestSequence) {
            archive.value = null;
            archiveError.value = formatRequestError(error, 'Jahresarchiv konnte nicht geladen werden. Bitte Verbindung prüfen und erneut versuchen.');
        }
    } finally {
        if (sequence === archiveRequestSequence) {
            archiveLoading.value = false;
        }
    }
}

function selectDepot(depotId) {
    if (depotId === null || depotId === undefined || depotId === selectedDepotId.value) {
        return;
    }

    selectedDepotId.value = depotId;
    selectedYear.value = null;
    years.value = [];
    yearsError.value = '';
    yearsRequestSequence += 1;
    resetDetailState();

    loadYears(depotId);
}

async function loadYears(depotId, options = {}) {
    const sequence = ++yearsRequestSequence;

    yearsLoading.value = true;
    yearsError.value = '';

    try {
        const data = await request(`/admin/depot-year-archive/${depotId}`);

        if (sequence !== yearsRequestSequence || selectedDepotId.value !== depotId) {
            return;
        }

        years.value = Array.isArray(data.years)
            ? [...data.years].sort((a, b) => b.year - a.year)
            : [];

        const defaultYearEntry = years.value.find((item) => item.status !== 'current') ?? null;
        const targetYear = options.keepYear && years.value.some((item) => item.year === selectedYear.value)
            ? selectedYear.value
            : defaultYearEntry?.year ?? null;

        selectedYear.value = targetYear;

        if (targetYear !== null) {
            detail.value = null;
            detailError.value = '';
            await loadYearDetail(depotId, targetYear, { keepVersion: options.keepVersion === true });
        } else {
            resetDetailState();
        }
    } catch (error) {
        if (sequence === yearsRequestSequence) {
            years.value = [];
            selectedYear.value = null;
            yearsError.value = formatRequestError(error, 'Jahresliste konnte nicht geladen werden.');
        }
    } finally {
        if (sequence === yearsRequestSequence) {
            yearsLoading.value = false;
        }
    }
}

function selectYear(year) {
    selectedYear.value = year ?? null;
    resetDetailState();

    if (selectedYear.value === null) {
        return;
    }

    const yearEntry = years.value.find((item) => item.year === selectedYear.value);

    if (yearEntry?.status === 'current') {
        return;
    }

    loadYearDetail(selectedDepotId.value, selectedYear.value);
}

async function loadYearDetail(depotId, year, options = {}) {
    if (depotId === null || depotId === undefined || year === null || year === undefined) {
        return;
    }

    const sequence = ++detailRequestSequence;

    detailLoading.value = true;
    detailError.value = '';

    try {
        const data = await request(`/admin/depot-year-archive/${depotId}/${year}`);

        if (sequence !== detailRequestSequence || selectedDepotId.value !== depotId || selectedYear.value !== year) {
            return;
        }

        detail.value = data;
        const preferredKey = options.keepVersion && !options.forceLatestRevision ? selectedVersionKey.value : null;
        selectedVersionKey.value = resolveVersionKey(data, preferredKey);
    } catch (error) {
        if (sequence === detailRequestSequence) {
            detail.value = null;
            detailError.value = formatRequestError(error, `Jahresabschluss ${year} konnte nicht geladen werden.`);
        }
    } finally {
        if (sequence === detailRequestSequence) {
            detailLoading.value = false;
        }
    }
}

function retryArchive() {
    selectedDepotId.value = null;
    years.value = [];
    selectedYear.value = null;
    resetDetailState();
    loadArchive();
}

function selectProposal() {
    if (detail.value?.proposal) {
        selectedVersionKey.value = 'proposal';
    }
}

async function prepareYear() {
    if (isPrepareDisabled.value) {
        return;
    }

    const depotId = selectedDepotId.value;
    const year = selectedYear.value;
    const reason = prepareReason.value.trim();

    preparing.value = true;
    actionError.value = '';
    actionMessage.value = '';
    approveConfirmOpen.value = false;

    try {
        const data = await request(`/admin/depot-year-archive/${depotId}/${year}/prepare`, {
            method: 'POST',
            body: JSON.stringify(reason ? { reason } : {}),
        });

        if (selectedDepotId.value !== depotId || selectedYear.value !== year) {
            return;
        }

        detail.value = data;
        detailError.value = '';
        selectedVersionKey.value = data.proposal
            ? 'proposal'
            : resolveVersionKey(data);
        prepareReason.value = '';
        actionMessage.value = 'Vorschlag wurde vorbereitet. Bestehende Fassungen bleiben unverändert.';
    } catch (error) {
        if (selectedDepotId.value === depotId && selectedYear.value === year) {
            actionError.value = formatRequestError(error, 'Vorschlag konnte nicht vorbereitet werden.');
        }
    } finally {
        preparing.value = false;
    }
}

function startApproveConfirmation() {
    if (!canManage.value || !canApproveProposal.value || !isProposalSelected.value) {
        approveConfirmOpen.value = false;
        return;
    }

    actionError.value = '';
    actionMessage.value = '';
    approveConfirmOpen.value = true;
}

async function confirmApproveProposal() {
    if (!canManage.value || !canApproveProposal.value || !isProposalSelected.value || approving.value || !detail.value?.proposal) {
        approveConfirmOpen.value = false;
        return;
    }

    const depotId = selectedDepotId.value;
    const year = selectedYear.value;
    const proposalId = detail.value.proposal.id;

    approving.value = true;
    actionError.value = '';
    actionMessage.value = '';

    try {
        await request(`/admin/depot-year-archive/${depotId}/${year}/approve`, {
            method: 'POST',
            body: JSON.stringify({ proposal_id: proposalId }),
        });

        if (selectedDepotId.value !== depotId || selectedYear.value !== year) {
            return;
        }

        approveConfirmOpen.value = false;
        await loadYearDetail(depotId, year, { forceLatestRevision: true });

        if (!detail.value || selectedDepotId.value !== depotId || selectedYear.value !== year) {
            return;
        }

        actionMessage.value = 'Die neue Fassung wurde veröffentlicht und ausgewählt.';

        if (detail.value?.status) {
            years.value = years.value.map((item) => (item.year === year
                ? { ...item, status: detail.value.status }
                : item));
        }
    } catch (error) {
        if (selectedDepotId.value === depotId && selectedYear.value === year) {
            actionError.value = formatRequestError(error, 'Freigabe fehlgeschlagen. Bitte erneut versuchen.');
        }
    } finally {
        approving.value = false;
    }
}

function openCurrentOverview() {
    if (!canOpenCurrentInActiveDepot.value) {
        return;
    }

    emit('open-current');
}

watch(selectedVersionKey, () => {
    approveConfirmOpen.value = false;
});

onMounted(loadArchive);
onBeforeUnmount(() => {
    archiveRequestSequence += 1;
    yearsRequestSequence += 1;
    detailRequestSequence += 1;
});
</script>

<template>
    <section class="depot-year-archive" aria-label="Jahresarchiv">
        <div class="archive-header mb-4">
            <h2 class="text-h5 font-weight-medium">Jahresarchiv</h2>
            <p class="text-body-2 text-medium-emphasis mt-2 mb-0 archive-intro">
                Schreibgeschützte Jahresabschlüsse nach Depot und Jahr. Angezeigt werden veröffentlichte Fassungen ohne Live-Berechnung.
            </p>
        </div>

        <div v-if="archiveLoading && !archive" class="archive-loading py-6" role="status" aria-live="polite">
            <v-progress-linear indeterminate color="primary" class="mb-3" />
            <span class="text-body-2 text-medium-emphasis">Lade Jahresarchiv …</span>
        </div>

        <template v-else>
            <v-alert
                v-if="archiveError"
                type="error"
                variant="tonal"
                density="compact"
                role="alert"
                class="mb-4"
            >
                <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                    <span>{{ archiveError }}</span>
                    <v-btn size="small" variant="outlined" color="error" @click="retryArchive">Erneut versuchen</v-btn>
                </div>
            </v-alert>

            <v-alert
                v-else-if="archive && depots.length === 0"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-4"
            >
                Kein Depot für das Jahresarchiv vorhanden.
            </v-alert>

            <template v-if="archive && depots.length > 0">
                <div class="archive-selector-block mb-6" role="group" aria-label="Depot und Jahr auswählen">
                    <v-select
                        :model-value="selectedDepotId"
                        :items="depotItems"
                        label="Depot"
                        variant="outlined"
                        density="compact"
                        hide-details="auto"
                        :disabled="preparing || approving"
                        @update:model-value="selectDepot"
                    />
                    <v-select
                        :model-value="selectedYear"
                        :items="yearItems"
                        label="Jahr"
                        variant="outlined"
                        density="compact"
                        hide-details="auto"
                        :disabled="yearsLoading || years.length === 0 || preparing || approving"
                        :loading="yearsLoading"
                        @update:model-value="selectYear"
                    />
                </div>

                <v-progress-linear v-if="yearsLoading" indeterminate color="primary" class="mb-4" />

                <v-alert
                    v-if="yearsError"
                    type="error"
                    variant="tonal"
                    density="compact"
                    role="alert"
                    class="mb-4"
                >
                    <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                        <span>{{ yearsError }}</span>
                        <v-btn size="small" variant="outlined" color="error" @click="loadYears(selectedDepotId)">
                            Erneut versuchen
                        </v-btn>
                    </div>
                </v-alert>

                <div v-else-if="!yearsLoading && years.length === 0" class="archive-empty py-4" role="status">
                    <p class="text-body-2 text-medium-emphasis mb-0">
                        Für das gewählte Depot sind keine Jahre im Archiv vorhanden.
                    </p>
                </div>

                <div v-else-if="isCurrentYearSelected || selectedYear === null" class="archive-current-panel py-2">
                    <template v-if="isCurrentYearSelected">
                        <div class="d-flex flex-wrap align-center ga-2 mb-3">
                            <h3 class="text-h6 font-weight-medium mb-0">Jahr {{ selectedYear }}</h3>
                            <v-chip size="small" color="primary" variant="tonal">Laufend</v-chip>
                            <v-chip v-if="selectedYearEntry?.retroactive" size="small" variant="tonal">Nachträglich erstellt</v-chip>
                            <v-chip v-if="selectedYearEntry?.partial" size="small" variant="tonal">Teiljahr</v-chip>
                        </div>
                        <p class="text-body-2 text-medium-emphasis mb-4">
                            Für das laufende Jahr gibt es noch keinen archivierten Abschluss.
                        </p>
                    </template>
                    <template v-else>
                        <p class="text-body-2 text-medium-emphasis mb-4">
                            Für dieses Depot liegt noch kein abgeschlossener oder verfügbarer Abschluss eines vergangenen Jahres vor.
                        </p>
                    </template>

                    <div v-if="isCurrentYearSelected || currentYearEntry">
                        <v-btn
                            color="primary"
                            variant="tonal"
                            prepend-icon="mdi-briefcase-outline"
                            :disabled="!canOpenCurrentInActiveDepot"
                            @click="openCurrentOverview"
                        >
                            Aktuelle Auswertung im aktiven Depot
                        </v-btn>
                        <p v-if="!canOpenCurrentInActiveDepot" class="text-caption text-medium-emphasis mt-2 mb-0">
                            Aktuelle Auswertung im aktiven Depot – das gewählte Depot ist derzeit nicht aktiv.
                        </p>
                    </div>
                </div>

                <template v-else-if="selectedYear !== null">
                    <div v-if="detailLoading" class="archive-loading py-6" role="status" aria-live="polite">
                        <v-progress-linear indeterminate color="primary" class="mb-3" />
                        <span class="text-body-2 text-medium-emphasis">Lade Jahresabschluss {{ selectedYear }} …</span>
                    </div>

                    <v-alert
                        v-else-if="detailError"
                        type="error"
                        variant="tonal"
                        density="compact"
                        role="alert"
                        class="mb-4"
                    >
                        <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                            <span>{{ detailError }}</span>
                            <v-btn
                                size="small"
                                variant="outlined"
                                color="error"
                                @click="loadYearDetail(selectedDepotId, selectedYear)"
                            >
                                Erneut versuchen
                            </v-btn>
                        </div>
                    </v-alert>

                    <div v-if="detail && !detailLoading" class="archive-detail">
                        <div class="archive-detail-heading mb-4">
                            <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                                <div class="d-flex flex-wrap align-center ga-2">
                                    <h3 class="text-h6 font-weight-medium mb-0">Abschluss {{ detail.year ?? selectedYear }}</h3>
                                    <v-chip size="small" :color="statusColor(detail.status)" variant="tonal">
                                        {{ statusLabel(detail.status) }}
                                    </v-chip>
                                    <v-chip v-if="detail.retroactive" size="small" color="secondary" variant="tonal">
                                        Nachträglich erstellt
                                    </v-chip>
                                    <v-chip v-if="detail.partial" size="small" color="info" variant="tonal">
                                        Teiljahr
                                    </v-chip>
                                    <v-chip size="small" variant="outlined">Schreibgeschützt</v-chip>
                                </div>
                            </div>
                        </div>

                        <v-alert
                            v-if="detail.proposal || detail.review_suggested"
                            type="warning"
                            variant="tonal"
                            density="compact"
                            class="mb-4 archive-proposal-alert"
                        >
                            <div class="d-flex flex-wrap align-center justify-space-between ga-3">
                                <div>
                                    <div class="font-weight-medium">
                                        {{ detail.proposal ? (isInitialProposal ? 'Abschluss in Prüfung' : 'Korrektur offen') : 'Prüfung empfohlen' }}
                                    </div>
                                    <div v-if="detail.proposal" class="text-body-2 mt-1">
                                        <span v-if="detail.proposal.reason">{{ detail.proposal.reason }} · </span>
                                        <span>Vorschlag vom {{ formatDateTime(detail.proposal.created_at) }}</span>
                                    </div>
                                    <div v-else class="text-body-2 mt-1">
                                        Die Prüfung der letzten veröffentlichten Fassung wird empfohlen.
                                    </div>
                                </div>
                                <v-btn
                                    v-if="detail.proposal && !isProposalSelected"
                                    size="small"
                                    variant="outlined"
                                    color="warning"
                                    @click="selectProposal"
                                >
                                    Vorschlag ansehen
                                </v-btn>
                            </div>
                        </v-alert>

                        <v-alert
                            v-if="actionMessage"
                            type="success"
                            variant="tonal"
                            density="compact"
                            class="mb-4"
                            role="status"
                        >
                            {{ actionMessage }}
                        </v-alert>
                        <v-alert
                            v-if="actionError"
                            type="error"
                            variant="tonal"
                            density="compact"
                            class="mb-4"
                            role="alert"
                        >
                            {{ actionError }}
                        </v-alert>

                        <div v-if="versionItems.length > 0" class="archive-version-bar mb-4">
                            <v-select
                                :model-value="selectedVersionKey"
                                :items="versionItems"
                                label="Fassung"
                                variant="outlined"
                                density="compact"
                                hide-details
                                class="archive-version-select"
                                @update:model-value="selectedVersionKey = $event"
                            />
                            <div class="archive-version-meta text-body-2 text-medium-emphasis">
                                <template v-if="selectedRevision">
                                    <div>
                                        Freigegeben am {{ formatDateTime(selectedRevision.approved_at) }}
                                        <span v-if="selectedRevision.approved_by"> · {{ selectedRevision.approved_by }}</span>
                                    </div>
                                    <div v-if="selectedRevision.reason">Grund: {{ selectedRevision.reason }}</div>
                                </template>
                                <template v-else-if="isProposalSelected && detail.proposal">
                                    <div>Unveröffentlichter Vorschlag · erstellt am {{ formatDateTime(detail.proposal.created_at) }}</div>
                                    <div v-if="detail.proposal.reason">Begründung: {{ detail.proposal.reason }}</div>
                                </template>
                            </div>
                        </div>

                        <p v-else class="text-body-2 text-medium-emphasis mb-4">
                            Für dieses Jahr wurde noch keine Fassung veröffentlicht.
                        </p>

                        <template v-if="activeSnapshot">
                            <v-alert
                                v-if="activeIssues.length > 0"
                                type="warning"
                                variant="tonal"
                                density="compact"
                                class="mb-4"
                            >
                                <div class="font-weight-medium mb-1">Offene Prüfpunkte</div>
                                <ul class="archive-issue-list mb-0 pl-5">
                                    <li v-for="(issue, index) in activeIssues" :key="`${issue.code ?? 'issue'}-${index}`">
                                        {{ issue.message || issue.code }}
                                    </li>
                                </ul>
                            </v-alert>

                            <section class="archive-section mb-6" aria-label="Kennzahlen">
                                <h4 class="text-subtitle-1 font-weight-medium mb-3">Kennzahlen</h4>
                                <dl class="archive-metrics archive-core-metrics">
                                    <div v-for="metric in coreMetricRows" :key="metric.key" class="archive-metric">
                                        <dt class="text-caption text-medium-emphasis">{{ metric.label }}</dt>
                                        <dd class="text-body-1 font-weight-medium tabular-nums mb-0">{{ metric.value }}</dd>
                                        <div v-if="metric.note" class="text-caption text-medium-emphasis">{{ metric.note }}</div>
                                    </div>
                                </dl>
                            </section>

                            <section v-if="comparisonRows.length > 0" class="archive-section mb-6" aria-label="Versionsvergleich">
                                <h4 class="text-subtitle-1 font-weight-medium mb-1">Vergleich zur vorigen Fassung</h4>
                                <p class="text-caption text-medium-emphasis mb-3">{{ comparisonLabel }}</p>
                                <div class="archive-table-wrap">
                                    <v-table density="compact">
                                        <thead>
                                            <tr>
                                                <th>Kennzahl</th>
                                                <th class="text-right">Vorige Fassung</th>
                                                <th class="text-right">Auswahl</th>
                                                <th class="text-right">Differenz</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="row in comparisonRows" :key="row.key">
                                                <td>{{ row.label }}</td>
                                                <td class="text-right tabular-nums">{{ row.previous }}</td>
                                                <td class="text-right tabular-nums">{{ row.current }}</td>
                                                <td class="text-right tabular-nums">{{ row.delta }}</td>
                                            </tr>
                                        </tbody>
                                    </v-table>
                                </div>
                            </section>

                            <v-expansion-panels variant="accordion" class="archive-detail-panels mb-6">
                                <v-expansion-panel>
                                    <v-expansion-panel-title>Zahlungsflüsse und Kontoguthaben</v-expansion-panel-title>
                                    <v-expansion-panel-text>
                                        <dl class="archive-flow-metrics">
                                            <div v-for="metric in flowMetricRows" :key="metric.key" class="archive-metric">
                                                <dt class="text-caption text-medium-emphasis">{{ metric.label }}</dt>
                                                <dd class="text-body-1 font-weight-medium tabular-nums mb-0">{{ metric.value }}</dd>
                                            </div>
                                        </dl>
                                    </v-expansion-panel-text>
                                </v-expansion-panel>

                                <v-expansion-panel>
                                    <v-expansion-panel-title>Monatsstände ({{ activeMonths.length }})</v-expansion-panel-title>
                                    <v-expansion-panel-text>
                                        <div v-if="activeMonths.length > 0" class="archive-table-wrap">
                                            <v-table density="compact">
                                                <thead>
                                                    <tr>
                                                        <th>Monat</th>
                                                        <th class="text-right">Monatsstand (EUR)</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr v-for="(month, index) in activeMonths" :key="month.date ?? index">
                                                        <td>{{ formatDate(month.date) }}</td>
                                                        <td class="text-right tabular-nums">{{ formatWithSuffix(month.value, ' EUR') }}</td>
                                                    </tr>
                                                </tbody>
                                            </v-table>
                                        </div>
                                        <p v-else class="text-body-2 text-medium-emphasis mb-0">Keine Monatsstände enthalten.</p>
                                    </v-expansion-panel-text>
                                </v-expansion-panel>

                                <v-expansion-panel>
                                    <v-expansion-panel-title>
                                        Schlusspositionen, Quellen &amp; Abfrage ({{ activePositions.length }})
                                    </v-expansion-panel-title>
                                    <v-expansion-panel-text>
                                        <div v-if="activePositions.length > 0" class="archive-table-wrap">
                                            <v-table density="compact">
                                                <thead>
                                                    <tr>
                                                        <th>Position</th>
                                                        <th class="text-right">Stück</th>
                                                        <th class="text-right">Kurs</th>
                                                        <th>Kursdatum</th>
                                                        <th>Abfrage</th>
                                                        <th>Quellen</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr v-for="(position, index) in activePositions" :key="position.holding_id ?? position.symbol ?? index">
                                                        <td>
                                                            <div class="font-weight-medium">{{ position.name || position.symbol || '–' }}</div>
                                                            <div class="text-caption text-medium-emphasis">{{ position.symbol || '–' }}</div>
                                                        </td>
                                                        <td class="text-right tabular-nums">{{ formatPieces(position.pieces) }}</td>
                                                        <td class="text-right tabular-nums">
                                                            {{ position.currency ? formatWithSuffix(position.price, ` ${position.currency}`) : formatWithSuffix(position.price) }}
                                                        </td>
                                                        <td class="text-nowrap">{{ formatDate(position.price_at) }}</td>
                                                        <td class="text-nowrap">{{ formatDateTime(position.fetched_at) }}</td>
                                                        <td>{{ formatSourceWithMarkers(position) }}</td>
                                                    </tr>
                                                </tbody>
                                            </v-table>
                                        </div>
                                        <p v-else class="text-body-2 text-medium-emphasis mb-2">Keine Schlusspositionen enthalten.</p>
                                        <p class="text-caption text-medium-emphasis mb-0">
                                            Methode: {{ activeSnapshot.method || '–' }} · Schlussstand: {{ formatDate(activeSnapshot.closing?.date) }}
                                        </p>
                                    </v-expansion-panel-text>
                                </v-expansion-panel>

                                <v-expansion-panel>
                                    <v-expansion-panel-title>Buchungen ({{ activeTransactions.length }})</v-expansion-panel-title>
                                    <v-expansion-panel-text>
                                        <div v-if="activeTransactions.length > 0" class="archive-table-wrap">
                                            <v-table density="compact">
                                                <thead>
                                                    <tr>
                                                        <th>Datum</th>
                                                        <th>Typ</th>
                                                        <th>Symbol</th>
                                                        <th class="text-right">Stück</th>
                                                        <th class="text-right">Betrag</th>
                                                        <th class="text-right">Cash-Veränderung</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <tr v-for="(transaction, index) in activeTransactions" :key="transaction.id ?? index">
                                                        <td class="text-nowrap">{{ formatDate(transaction.date) }}</td>
                                                        <td>{{ transactionTypeLabel(transaction.type) }}</td>
                                                        <td>{{ transaction.symbol || '–' }}</td>
                                                        <td class="text-right tabular-nums">{{ formatPieces(transaction.pieces) }}</td>
                                                        <td class="text-right tabular-nums">{{ formatWithSuffix(transaction.amount) }}</td>
                                                        <td class="text-right tabular-nums">{{ formatWithSuffix(transaction.cash_delta) }}</td>
                                                    </tr>
                                                </tbody>
                                            </v-table>
                                        </div>
                                        <p v-else class="text-body-2 text-medium-emphasis mb-0">Keine Buchungen enthalten.</p>
                                    </v-expansion-panel-text>
                                </v-expansion-panel>
                            </v-expansion-panels>
                        </template>

                        <div v-if="canManage" class="archive-management-section pt-4">
                            <h4 class="text-subtitle-1 font-weight-medium mb-1">Abschluss verwalten</h4>
                            <p class="text-body-2 text-medium-emphasis mb-3">
                                Neue Berechnungen erstellen immer einen Vorschlag. Veröffentlichte Fassungen werden nicht verändert.
                            </p>

                            <div class="archive-prepare-form mb-5">
                                <v-text-field
                                    v-model="prepareReason"
                                    :label="isClosedDetail ? 'Begründung (Pflicht)' : 'Begründung (optional)'"
                                    variant="outlined"
                                    density="compact"
                                    :disabled="preparing || approving"
                                    hide-details="auto"
                                    class="mb-3"
                                />
                                <v-btn
                                    color="primary"
                                    variant="tonal"
                                    prepend-icon="mdi-calculator-variant-outline"
                                    :disabled="isPrepareDisabled"
                                    :loading="preparing"
                                    @click="prepareYear"
                                >
                                    {{ prepareButtonLabel }}
                                </v-btn>
                            </div>

                            <div v-if="detail.proposal && isProposalSelected" class="archive-approve-block">
                                <div class="text-body-2 font-weight-medium mb-2">Vorschlag freigeben</div>
                                <p v-if="approveBlockedReason" class="text-body-2 text-medium-emphasis mb-3">
                                    {{ approveBlockedReason }}
                                </p>

                                <div v-if="!approveConfirmOpen">
                                    <v-btn
                                        color="primary"
                                        variant="flat"
                                        prepend-icon="mdi-check-circle-outline"
                                        :disabled="!canApproveProposal || preparing || approving"
                                        @click="startApproveConfirmation"
                                    >
                                        Vorschlag freigeben
                                    </v-btn>
                                </div>
                                <div
                                    v-else
                                    class="archive-confirm-box pa-3"
                                    role="group"
                                    aria-label="Freigabe bestätigen"
                                >
                                    <p class="text-body-2 mb-3">
                                        Vorschlag wirklich als neue Fassung veröffentlichen? Bestehende Fassungen bleiben unverändert erhalten.
                                    </p>
                                    <div class="d-flex flex-wrap ga-2">
                                        <v-btn
                                            color="primary"
                                            variant="flat"
                                            size="small"
                                            :loading="approving"
                                            :disabled="approving"
                                            @click="confirmApproveProposal"
                                        >
                                            Ja, endgültig freigeben
                                        </v-btn>
                                        <v-btn
                                            variant="text"
                                            size="small"
                                            :disabled="approving"
                                            @click="approveConfirmOpen = false"
                                        >
                                            Abbrechen
                                        </v-btn>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </template>
        </template>
    </section>
</template>

<style scoped>
.depot-year-archive {
    min-width: 0;
}

.archive-intro {
    max-width: 68ch;
}

.archive-selector-block {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding: 16px;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
    max-width: 820px;
}

@media (min-width: 600px) {
    .archive-selector-block {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        align-items: start;
    }
}

.archive-version-bar {
    display: block;
    max-width: 420px;
}

.archive-version-select {
    width: 100%;
    max-width: 100%;
}

.archive-version-meta {
    min-width: 0;
}

.archive-metrics {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin: 0;
    padding: 12px;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 12px;
    background: rgb(var(--v-theme-surface));
}

@media (min-width: 1024px) {
    .archive-core-metrics {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}

.archive-flow-metrics {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr));
    gap: 12px 20px;
    margin: 0;
}

.archive-metric {
    min-width: 0;
}

.archive-metric dd {
    overflow-wrap: anywhere;
}

.archive-metric dt {
    margin-bottom: 2px;
}

.archive-metric dt,
.archive-metric dd,
.archive-metric > div {
    overflow-wrap: anywhere;
}

.archive-table-wrap {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
}

.archive-detail-panels {
    max-width: 100%;
}

.archive-confirm-box {
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 10px;
    max-width: 560px;
}
</style>
