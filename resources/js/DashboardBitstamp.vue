<script setup>
import { computed } from 'vue';
import { isValidDashboardBitstamp, parseBitstampFetchedAt } from './utils/dashboardBitstamp';

const props = defineProps({
    bitstamp: {
        type: Object,
        default: null,
    },
    loading: {
        type: Boolean,
        default: false,
    },
    error: {
        type: String,
        default: '',
    },
});

const priceFormatter = new Intl.NumberFormat('de-DE', {
    style: 'currency',
    currency: 'EUR',
    currencyDisplay: 'code',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const timestampFormatter = new Intl.DateTimeFormat('de-DE', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Europe/Vienna',
    timeZoneName: 'short',
});

const valueAvailable = computed(() => isValidDashboardBitstamp(props.bitstamp));
const priceLabel = computed(() => (valueAvailable.value ? priceFormatter.format(props.bitstamp.value_eur) : ''));
const timestamp = computed(() => parseBitstampFetchedAt(props.bitstamp?.fetched_at));
const datetime = computed(() => (valueAvailable.value ? props.bitstamp.fetched_at : null));
const timestampLabel = computed(() => (timestamp.value ? timestampFormatter.format(timestamp.value) : ''));
const isInitialLoading = computed(() => !valueAvailable.value && (
    props.loading || (props.bitstamp === null && props.error === '')
));
</script>

<template>
    <v-card
        tag="section"
        class="dashboard-bitstamp-card"
        flat
        border
        rounded="xl"
        aria-label="Bitstamp"
        :aria-busy="loading"
    >
        <v-card-text class="pa-0">
            <div>
                <h2 class="bitstamp-title">Bitstamp</h2>
                <p class="bitstamp-subtitle">Gesamtwert von Haupt- und Unterkonto</p>
            </div>

            <div
                v-if="isInitialLoading"
                class="bitstamp-loading"
                role="status"
                aria-live="polite"
            >
                Bitstamp-Wert wird geladen …
            </div>

            <div v-else-if="valueAvailable" class="bitstamp-value-block">
                <p class="bitstamp-price font-weight-bold tabular-nums text-alternative-asset-value">{{ priceLabel }}</p>
                <p class="bitstamp-timestamp">
                    Abfrage:
                    <time :datetime="datetime">{{ timestampLabel }}</time>
                </p>
            </div>

            <p v-else class="bitstamp-unavailable" role="status">Derzeit nicht verfügbar</p>

            <p
                v-if="error !== '' && valueAvailable && !isInitialLoading"
                class="bitstamp-error-note"
                role="status"
            >
                Aktualisierung fehlgeschlagen. Angezeigt wird der letzte verfügbare Stand.
            </p>
        </v-card-text>
    </v-card>
</template>

<style scoped>
.dashboard-bitstamp-card {
    background: rgb(var(--v-theme-surface));
    border-color: rgba(var(--v-border-color), var(--v-border-opacity));
    min-width: 0;
    padding: 14px 16px;
}

.bitstamp-title {
    color: rgb(var(--v-theme-on-surface));
    font-size: 0.95rem;
    font-weight: 750;
    line-height: 1.25;
    margin: 1px 0 0;
}

.bitstamp-subtitle {
    color: rgba(var(--v-theme-on-surface), 0.72);
    font-size: 0.75rem;
    line-height: 1.4;
    margin: 3px 0 0;
}

.bitstamp-loading {
    color: rgba(var(--v-theme-on-surface), 0.78);
    font-size: 0.8rem;
    margin-top: 12px;
}

.bitstamp-value-block {
    margin-top: 12px;
}

.bitstamp-price {
    font-size: 1.2rem;
    font-variant-numeric: tabular-nums;
    line-height: 1.25;
    margin: 0;
}

.bitstamp-timestamp {
    color: rgba(var(--v-theme-on-surface), 0.74);
    font-size: 0.72rem;
    line-height: 1.4;
    margin: 4px 0 0;
}

.bitstamp-unavailable {
    color: rgba(var(--v-theme-on-surface), 0.85);
    font-size: 0.85rem;
    font-weight: 600;
    margin: 12px 0 0;
}

.bitstamp-error-note {
    color: rgba(var(--v-theme-on-surface), 0.78);
    font-size: 0.72rem;
    margin: 10px 0 0;
}
</style>
