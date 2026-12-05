<script setup>
import { computed, ref, watch } from 'vue';
import DataSourceMarkers from './DataSourceMarkers.vue';
import { formatPriceValue } from './utils/numberFormatters';

const props = defineProps({
    history: { type: Object, default: null },
});
defineEmits(['retry']);

const pageSize = 20;
const visibleCount = ref(pageSize);
const prices = computed(() => props.history?.data?.prices ?? []);
const dateFormatter = new Intl.DateTimeFormat('de-AT', { dateStyle: 'medium', timeZone: 'UTC' });

watch(() => props.history?.data, () => {
    visibleCount.value = pageSize;
});

function formatDate(date) {
    return dateFormatter.format(new Date(date + 'T00:00:00Z'));
}

function formatChange(change) {
    if (change === null) {
        return '–';
    }

    return (change > 0 ? '+' : '') + change.toFixed(2) + '%';
}
</script>

<template>
    <section class="depot-holding-history" :aria-busy="history?.loading ?? false" aria-label="Tageswerte">
        <h3 class="text-body-2 font-weight-bold">
            Tageswerte
            <template v-if="history?.data?.started_on">
                seit <time :datetime="history.data.started_on">{{ formatDate(history.data.started_on) }}</time>
            </template>
        </h3>
        <p v-if="history?.loading" class="text-body-2 text-medium-emphasis" role="status">Tageswerte werden geladen …</p>
        <div v-else-if="history?.error" class="d-flex flex-wrap align-center ga-2">
            <p class="text-body-2" role="alert">Tageswerte konnten nicht geladen werden.</p>
            <v-btn size="small" variant="text" color="primary" @click="$emit('retry')">Erneut versuchen</v-btn>
        </div>
        <p v-else-if="!history?.data?.started_on" class="text-body-2 text-medium-emphasis">
            Für den aktuellen Bestand ist kein Kaufdatum hinterlegt.
        </p>
        <p v-else-if="prices.length === 0" class="text-body-2 text-medium-emphasis">
            Seit dem Kauf sind keine Schlusskurse gespeichert.
        </p>
        <template v-else>
            <table class="depot-holding-history-prices" aria-label="Schlusskurse seit Kauf">
                <thead>
                    <tr>
                        <th scope="col">Handelstag</th>
                        <th scope="col">Schlusskurs</th>
                        <th scope="col">Zum Vortag</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="price in prices.slice(0, visibleCount)" :key="price.trading_date">
                        <td><time :datetime="price.trading_date">{{ formatDate(price.trading_date) }}</time></td>
                        <td>
                            {{ formatPriceValue(price.close, history.data.currency, { showCurrency: true }) }}
                            <DataSourceMarkers :markers="price.source_markers" />
                        </td>
                        <td :class="{ 'text-success': price.change_percent > 0, 'text-error': price.change_percent < 0 }">
                            <span v-if="price.change_percent === null" title="Kurs des vorherigen Handelstags fehlt">–</span>
                            <template v-else>{{ formatChange(price.change_percent) }}</template>
                        </td>
                    </tr>
                </tbody>
            </table>
            <v-btn
                v-if="visibleCount < prices.length"
                size="small"
                variant="text"
                color="primary"
                @click="visibleCount += pageSize"
            >
                Ältere Handelstage anzeigen
            </v-btn>
        </template>
    </section>
</template>

<style scoped>
.depot-holding-history {
    background: rgba(var(--v-theme-on-surface), 0.035);
    border-inline-start: 2px solid rgba(var(--v-theme-primary), 0.6);
    border-radius: 0 6px 6px 0;
    display: grid;
    gap: 0.5rem;
    justify-items: start;
    max-width: 38rem;
    padding: 0.65rem 0.75rem;
    min-width: 0;
}

.depot-holding-history-prices {
    border-collapse: collapse;
    font-size: 0.8125rem;
    font-variant-numeric: tabular-nums;
    width: 100%;
}

.depot-holding-history-prices :is(th, td) {
    border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    padding: 0.35rem 0.25rem;
    text-align: right;
}

.depot-holding-history-prices :is(th, td):first-child {
    text-align: left;
}

.depot-holding-history-prices td {
    white-space: nowrap;
}
</style>
