<script setup>
import { Link } from '@inertiajs/vue3';
import Checkbox from '@/Components/Checkbox.vue';
import FormField from '@/Components/FormField.vue';
import InfoNote from '@/Components/InfoNote.vue';
import InputError from '@/Components/InputError.vue';
import NetworkChip from '@/Components/NetworkChip.vue';

/** Paso 3, opcional: un borrador por diseño, con sus cuentas, su texto y una fecha propuesta. */
const publication = defineModel('publication', { type: Object, required: true });
const props = defineProps({
    accounts: { type: Array, required: true },
    columns: { type: Array, required: true },
    pages: { type: Number, required: true },
    brand: { type: Object, required: true },
    errors: { type: Object, required: true },
});
const MODES = [
    { value: 'none', label: 'Sin fecha', help: 'Los borradores se quedan sin fecha y la pones después.' },
    { value: 'column', label: 'De una columna', help: 'Con el formato 2026-12-24 10:30 o 24/12/2026 10:30.' },
    { value: 'cadence', label: 'Cada ciertos días', help: 'La primera fila, el primer día; las demás, a intervalos iguales.' },
    { value: 'weekdays', label: 'Los días de la semana que marques', help: 'Una fila por cada día marcado, por orden.' },
];
const WEEKDAYS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

/** Por qué una cuenta no se puede elegir, o null si se puede. */
const unavailable = (account) => {
    if (!account.active) return 'Hay que reconectarla antes de usarla.';
    if (account.content_types.length === 0) return props.pages === 1 ? 'No admite publicaciones con una imagen.' : `No admite publicaciones con ${props.pages} imágenes.`;
    return null;
};
const toggle = (account, chosen) => {
    const { [account.id]: _, ...targets } = publication.value.targets;
    if (chosen) targets[account.id] = { content_type: account.content_types[0].value, board: account.boards[0]?.id ?? '' };
    publication.value.targets = targets;
};
const toggleDay = (day) => {
    const { schedule } = publication.value;
    schedule.weekdays = schedule.weekdays.includes(day) ? schedule.weekdays.filter((other) => other !== day) : [...schedule.weekdays, day];
};
</script>

<template>
    <div class="space-y-6">
        <InfoNote v-if="accounts.length === 0" title="Esta marca no tiene cuentas conectadas">
            <p
                >Puedes crear los diseños ahora y publicarlos cuando conectes una.
                <Link :href="route('brands.connections.index', brand.id)" class="font-medium underline"
                    >Conectar una cuenta</Link
                ></p
            >
        </InfoNote>
        <template v-else>
            <label class="flex items-start gap-3 rounded-xl border border-border p-4">
                <Checkbox v-model:checked="publication.enabled" class="mt-0.5" data-testid="bulk-publications" />
                <span>
                    <span class="block text-sm font-medium text-foreground-strong"
                        >Preparar también un borrador de publicación con cada diseño</span
                    >
                    <span class="mt-0.5 block text-sm text-foreground-muted"
                        >Nada se programa ni se publica: los borradores te esperan en el calendario para que los
                        revises.</span
                    >
                </span>
            </label>

            <template v-if="publication.enabled">
                <fieldset class="min-w-0" :aria-describedby="errors.targets ? 'bulk-targets-error' : undefined">
                    <legend class="text-sm font-semibold text-foreground-strong">Cuentas</legend>
                    <ul class="mt-2 space-y-2">
                        <li v-for="account in accounts" :key="account.id" class="rounded-xl border border-border p-3">
                            <label class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <Checkbox
                                    :checked="account.id in publication.targets"
                                    :disabled="unavailable(account) !== null && !(account.id in publication.targets)"
                                    class="disabled:opacity-50"
                                    @update:checked="toggle(account, $event)"
                                />
                                <span class="min-w-0 break-words text-sm font-medium">{{ account.name }}</span>
                                <NetworkChip :network="account.network" :label="account.network_label" />
                                <span v-if="unavailable(account)" class="text-xs text-foreground-muted">{{
                                    unavailable(account)
                                }}</span>
                            </label>
                            <div
                                v-if="publication.targets[account.id] && (account.content_types.length > 1 || account.network === 'pinterest')"
                                class="mt-3 grid gap-3 sm:grid-cols-2"
                            >
                                <label v-if="account.content_types.length > 1" class="block text-sm font-medium"
                                    >Tipo de publicación<span class="sr-only"> en {{ account.name }}</span>
                                    <select v-model="publication.targets[account.id].content_type" class="field mt-1">
                                        <option
                                            v-for="type in account.content_types"
                                            :key="type.value"
                                            :value="type.value"
                                            >{{ type.label }}</option
                                        >
                                    </select>
                                </label>
                                <label v-if="account.network === 'pinterest'" class="block text-sm font-medium"
                                    >Tablero<span class="sr-only"> de {{ account.name }}</span>
                                    <select v-model="publication.targets[account.id].board" class="field mt-1">
                                        <option v-if="account.boards.length === 0" value="">No hay tableros</option>
                                        <option v-for="board in account.boards" :key="board.id" :value="board.id">{{
                                            board.name
                                        }}</option>
                                    </select>
                                </label>
                            </div>
                        </li>
                    </ul>
                    <InputError id="bulk-targets-error" :message="errors.targets" class="mt-1" />
                </fieldset>

                <div class="max-w-md">
                    <label for="bulk-text-column" class="text-sm font-semibold text-foreground-strong"
                        >Texto de la publicación</label
                    >
                    <select id="bulk-text-column" v-model="publication.text_column" class="field mt-1">
                        <option value="">Sin texto: lo escribo después</option>
                        <option v-for="column in columns" :key="column" :value="column">{{ column }}</option>
                    </select>
                </div>

                <fieldset class="min-w-0">
                    <legend class="text-sm font-semibold text-foreground-strong">Fecha propuesta</legend>
                    <p class="mt-0.5 text-xs text-foreground-muted">En la hora de {{ brand.timezone ?? 'UTC' }}.</p>
                    <div class="mt-2 space-y-2">
                        <label v-for="mode in MODES" :key="mode.value" class="flex items-start gap-3 text-sm">
                            <input
                                v-model="publication.schedule.mode"
                                type="radio"
                                name="bulk-schedule"
                                :value="mode.value"
                                class="mt-0.5 border-control-border bg-surface text-check focus:ring-focus focus:ring-offset-surface"
                            />
                            <span
                                >{{ mode.label
                                }}<span class="block text-xs text-foreground-muted">{{ mode.help }}</span></span
                            >
                        </label>
                    </div>
                    <div
                        v-if="publication.schedule.mode !== 'none'"
                        class="mt-4 grid gap-4 rounded-xl bg-surface-hover p-4 sm:grid-cols-3"
                    >
                        <div v-if="publication.schedule.mode === 'column'" class="sm:col-span-2">
                            <FormField
                                id="bulk-date-column"
                                :error="errors.column"
                                error-class="mt-1"
                                v-slot="{ control }"
                            >
                                <label for="bulk-date-column" class="text-sm font-medium">Columna con la fecha</label>
                                <select v-bind="control" v-model="publication.schedule.column" class="field mt-1">
                                    <option value="">Elige una columna</option>
                                    <option
                                        v-for="column in columns"
                                        :key="column"
                                        :value="column"
                                        >{{ column }}</option
                                    >
                                </select>
                            </FormField>
                        </div>
                        <template v-else>
                            <div>
                                <FormField
                                    id="bulk-start"
                                    :error="errors.start_date"
                                    error-class="mt-1"
                                    v-slot="{ control }"
                                >
                                    <label for="bulk-start" class="text-sm font-medium">Primer día</label>
                                    <input
                                        v-bind="control"
                                        v-model="publication.schedule.start_date"
                                        type="date"
                                        class="field mt-1"
                                    />
                                </FormField>
                            </div>
                            <div>
                                <FormField id="bulk-time" :error="errors.time" error-class="mt-1" v-slot="{ control }">
                                    <label for="bulk-time" class="text-sm font-medium">Hora</label>
                                    <input
                                        v-bind="control"
                                        v-model="publication.schedule.time"
                                        type="time"
                                        class="field mt-1"
                                    />
                                </FormField>
                            </div>
                            <div v-if="publication.schedule.mode === 'cadence'">
                                <FormField
                                    id="bulk-every"
                                    :error="errors.every_days"
                                    error-class="mt-1"
                                    v-slot="{ control }"
                                >
                                    <label for="bulk-every" class="text-sm font-medium">Días entre publicaciones</label>
                                    <input
                                        v-bind="control"
                                        v-model="publication.schedule.every_days"
                                        type="number"
                                        min="1"
                                        max="365"
                                        class="field mt-1"
                                    />
                                </FormField>
                            </div>
                            <div
                                v-else
                                role="group"
                                aria-label="Días de la semana"
                                :aria-describedby="errors.weekdays ? 'bulk-weekdays-error' : undefined"
                                class="sm:col-span-3"
                            >
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        v-for="(day, index) in WEEKDAYS"
                                        :key="day"
                                        type="button"
                                        class="chip"
                                        :aria-pressed="publication.schedule.weekdays.includes(index + 1)"
                                        @click="toggleDay(index + 1)"
                                        >{{ day }}</button
                                    >
                                </div>
                                <InputError id="bulk-weekdays-error" :message="errors.weekdays" class="mt-1" />
                            </div>
                        </template>
                    </div>
                </fieldset>
            </template>
        </template>
    </div>
</template>
