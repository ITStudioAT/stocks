<script setup>
import { computed } from 'vue';

const props = defineProps({
    quotes: {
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

const metalDefinitions = [
    { symbol: 'XAU', label: 'Goldpreis' },
    { symbol: 'XAG', label: 'Silberpreis' },
];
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

const metalViews = computed(() => metalDefinitions.map(({ symbol, label }) => {
    const quote = props.quotes?.[symbol] ?? null;
    const priceAvailable = isValidPrice(quote?.price);
    const timestamp = priceAvailable ? parseTimestamp(quote?.updated_at) : null;

    return {
        symbol,
        label,
        priceAvailable,
        priceLabel: priceAvailable ? priceFormatter.format(quote.price) : '',
        datetime: timestamp ? quote.updated_at : null,
        timestampLabel: timestamp ? timestampFormatter.format(timestamp) : '',
        stale: Boolean(quote?.stale) || props.error !== '',
    };
}));
const hasAnyQuotePrice = computed(() => metalViews.value.some((metal) => metal.priceAvailable));
const isInitialLoading = computed(() => !hasAnyQuotePrice.value && (
    props.loading || (props.quotes === null && props.error === '')
));

function isValidPrice(value) {
    return typeof value === 'number' && Number.isFinite(value) && value > 0;
}

function parseTimestamp(value) {
    if (typeof value !== 'string' || value === '') {
        return null;
    }

    const timestamp = new Date(value);

    return Number.isNaN(timestamp.getTime()) ? null : timestamp;
}
</script>

<template>
    <v-card
        tag="section"
        class="dashboard-precious-metals-card"
        flat
        border
        rounded="xl"
        aria-label="Edelmetalle"
        :aria-busy="loading"
    >
        <v-card-text class="pa-0">
            <div class="precious-metals-header">
                <div>
                    <h2 class="precious-metals-title">Edelmetalle</h2>
                    <p class="precious-metals-subtitle">Spotpreise in EUR je Feinunze</p>
                </div>
                <p class="precious-metals-source">
                    Quelle:
                    <a
                        href="https://www.gold-api.com/docs"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="precious-metals-source-link"
                    >Gold-API.com</a>
                </p>
            </div>

            <div
                v-if="isInitialLoading"
                class="precious-metals-loading"
                role="status"
                aria-live="polite"
            >
                Edelmetallkurse werden geladen …
            </div>

            <div v-else class="precious-metals-grid">
                <section
                    v-for="metal in metalViews"
                    :key="metal.symbol"
                    class="precious-metal-item"
                    :data-testid="`precious-metal-${metal.symbol}`"
                    :aria-label="metal.label"
                >
                    <h3 class="precious-metal-label">{{ metal.label }}</h3>

                    <template v-if="metal.priceAvailable">
                        <p class="precious-metal-price font-weight-bold tabular-nums text-alternative-asset-value">{{ metal.priceLabel }}</p>
                        <p class="precious-metal-timestamp">
                            Stand:
                            <time v-if="metal.datetime" :datetime="metal.datetime">{{ metal.timestampLabel }}</time>
                            <template v-else>unbekannt</template>
                        </p>
                        <p v-if="metal.stale" class="precious-metal-stale">Zuletzt verfügbarer Kurs</p>
                    </template>

                    <p v-else class="precious-metal-unavailable">Derzeit nicht verfügbar</p>
                </section>
            </div>

            <p
                v-if="error !== '' && hasAnyQuotePrice && !isInitialLoading"
                class="precious-metals-error-note"
                role="status"
            >
                Aktualisierung fehlgeschlagen. Angezeigt werden zuletzt verfügbare Kurse.
            </p>
        </v-card-text>
    </v-card>
</template>

<style scoped>
.dashboard-precious-metals-card {
    background: rgb(var(--v-theme-surface));
    border-color: rgba(var(--v-border-color), var(--v-border-opacity));
    min-width: 0;
    padding: 14px 16px;
}

.precious-metals-header {
    align-items: flex-start;
    display: flex;
    flex-wrap: wrap;
    gap: 4px 16px;
    justify-content: space-between;
}

.precious-metals-title {
    color: rgb(var(--v-theme-on-surface));
    font-size: 0.95rem;
    font-weight: 750;
    line-height: 1.25;
    margin: 1px 0 0;
}

.precious-metals-subtitle {
    color: rgba(var(--v-theme-on-surface), 0.72);
    font-size: 0.75rem;
    line-height: 1.4;
    margin: 3px 0 0;
}

.precious-metals-source {
    color: rgba(var(--v-theme-on-surface), 0.68);
    font-size: 0.72rem;
    line-height: 1.4;
    margin: 0;
}

.precious-metals-source-link {
    color: inherit;
    text-decoration: underline;
    text-underline-offset: 3px;
}

.precious-metals-source-link:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
}

.precious-metals-loading {
    color: rgba(var(--v-theme-on-surface), 0.78);
    font-size: 0.8rem;
    margin-top: 12px;
}

.precious-metals-grid {
    display: grid;
    gap: 12px 24px;
    grid-template-columns: minmax(0, 1fr);
    margin-top: 12px;
}

@media (min-width: 600px) {
    .precious-metals-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

.precious-metal-item {
    min-width: 0;
}

.precious-metal-label {
    color: rgba(var(--v-theme-on-surface), 0.72);
    font-size: 0.75rem;
    font-weight: 650;
    line-height: 1.3;
    margin: 0;
}

.precious-metal-price {
    font-size: 1.2rem;
    line-height: 1.25;
    margin: 4px 0 0;
}

.precious-metal-timestamp,
.precious-metal-unavailable {
    color: rgba(var(--v-theme-on-surface), 0.74);
    font-size: 0.72rem;
    line-height: 1.4;
    margin: 4px 0 0;
}

.precious-metal-unavailable {
    color: rgba(var(--v-theme-on-surface), 0.85);
    font-size: 0.85rem;
    font-weight: 600;
    margin-top: 6px;
}

.precious-metal-stale {
    color: rgba(var(--v-theme-on-surface), 0.9);
    font-size: 0.72rem;
    font-weight: 650;
    line-height: 1.35;
    margin: 4px 0 0;
}

.precious-metals-error-note {
    color: rgba(var(--v-theme-on-surface), 0.78);
    font-size: 0.72rem;
    margin: 10px 0 0;
}
</style>
