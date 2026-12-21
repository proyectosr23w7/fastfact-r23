<script setup lang="ts">
import { Button } from '@/components/ui/button';
import ModulePageLayout from '@/layouts/modules/ModulePageLayout.vue';
import { apiClient } from '@/src/services/apiClient';
import { facturacionService } from '@/src/services/facturacionService';
import { computed, onMounted, ref } from 'vue';

type Punto = {
    id: number;
    sucursal_id: number;
    sucursal: string;
    codigo_sucursal: number;
    codigo: number;
    nombre: string;
    cuis_vigente: boolean;
    cufd_vigente: boolean;
    cufd_vigencia: string | null;
    catalogos: { tipo: string; exitosas: number }[];
};
type Factura = {
    id: number;
    numero: number;
    cuf: string | null;
    codigo_recepcion: string | null;
    estado: string;
    punto_venta_id: number;
};
type Estado = {
    configuracion: { soap: boolean; token: boolean; codigo_sistema: boolean };
    catalogos_requeridos: number;
    rondas_requeridas: number;
    puntos: Punto[];
    evidencia: {
        emisiones_en_linea: number;
        anulaciones: number;
        reversiones: number;
        eventos: number;
        ultimas_facturas: Factura[];
    };
};

const estado = ref<Estado | null>(null);
const puntoId = ref<number | ''>('');
const cargando = ref(false);
const ejecutando = ref<'cufd' | 'catalogos' | 'lote' | null>(null);
const mensaje = ref('');
const error = ref('');
const progreso = ref('');
const detener = ref(false);
const punto = computed(() =>
    estado.value?.puntos.find((item) => item.id === Number(puntoId.value)),
);
const matriz = computed(() =>
    [0, 1].map((codigo) =>
        estado.value?.puntos.find(
            (item) => item.codigo_sucursal === 0 && item.codigo === codigo,
        ),
    ),
);
const rondasPendientes = (item: Punto) =>
    Math.max(
        0,
        5 - Math.min(...item.catalogos.map((catalogo) => catalogo.exitosas)),
    );

const cargar = async () => {
    cargando.value = true;
    error.value = '';
    try {
        const response = await apiClient.get<Estado>(
            '/api/facturacion/pruebas-siat-v3/estado',
        );
        estado.value = response.data;
        if (
            !estado.value.puntos.some(
                (item) => item.id === Number(puntoId.value),
            )
        ) {
            puntoId.value =
                estado.value.puntos.find((item) => item.codigo === 1)?.id ??
                estado.value.puntos[0]?.id ??
                '';
        }
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'No se pudo consultar el estado del piloto.';
    } finally {
        cargando.value = false;
    }
};

const solicitarCufd = async () => {
    if (!punto.value) return;
    ejecutando.value = 'cufd';
    mensaje.value = '';
    error.value = '';
    try {
        await facturacionService.createCufd({
            sucursal_id: punto.value.sucursal_id,
            punto_venta_id: punto.value.id,
        });
        mensaje.value = 'CUFD solicitado. Comprueba su vigencia abajo.';
        await cargar();
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'No se pudo solicitar el CUFD.';
    } finally {
        ejecutando.value = null;
    }
};

const sincronizar = async () => {
    if (!punto.value) return;
    ejecutando.value = 'catalogos';
    mensaje.value = '';
    error.value = '';
    try {
        const response = await facturacionService.syncCatalogos({
            sucursal_id: punto.value.sucursal_id,
            punto_venta_id: punto.value.id,
        });
        mensaje.value =
            response.message ??
            'Sincronización terminada. Revisa el resultado por catálogo.';
        await cargar();
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'No se pudieron sincronizar los catálogos.';
    } finally {
        ejecutando.value = null;
    }
};

const ejecutarMatriz = async () => {
    const puntos = matriz.value;
    if (puntos.some((item) => !item || !item.cuis_vigente)) {
        error.value =
            'Casa Matriz necesita los puntos 0 y 1 con CUIS V3 vigente.';
        return;
    }
    ejecutando.value = 'lote';
    detener.value = false;
    error.value = '';
    mensaje.value = '';
    try {
        for (const item of puntos) {
            if (!item) continue;
            const rondas = rondasPendientes(item);
            for (let ronda = 1; ronda <= rondas; ronda++) {
                if (detener.value) break;
                progreso.value = `Punto ${item.codigo}: sincronización ${ronda} de ${rondas} pendientes`;
                const response = await facturacionService.syncCatalogos({
                    sucursal_id: item.sucursal_id,
                    punto_venta_id: item.id,
                });
                await cargar();
                if (response.success === false)
                    throw new Error(
                        response.message ??
                            `SIAT observó la sincronización del punto ${item.codigo}.`,
                    );
            }
            if (detener.value) break;
        }
        mensaje.value = detener.value
            ? 'Secuencia detenida. Revisa los conteos antes de continuar.'
            : 'Secuencia terminada. Comprueba que cada catálogo tenga cinco respuestas exitosas por punto.';
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'La secuencia se detuvo por un error.';
    } finally {
        progreso.value = '';
        ejecutando.value = null;
        await cargar();
    }
};

onMounted(cargar);
</script>

<template>
    <ModulePageLayout
        title="Pruebas SIAT V3"
        description="Recorrido rápido de validación en el ambiente piloto."
        :breadcrumbs="[
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Pruebas SIAT V3', href: '/facturacion/pruebas-siat-v3' },
        ]"
    >
        <div class="space-y-5">
            <p
                class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"
            >
                Haz el respaldo antes de emitir. Restaurar la base local no
                elimina las facturas ni las pruebas registradas en el piloto
                SIAT; guarda los CUF y códigos de recepción para la validación.
            </p>
            <section class="company-panel space-y-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold">
                            Preparación del punto
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Selecciona el punto que usarás en las pruebas. El
                            punto 1 se propone cuando existe.
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        :disabled="cargando"
                        @click="cargar"
                        >Actualizar estado</Button
                    >
                </div>
                <p
                    v-if="error"
                    role="alert"
                    class="rounded-lg bg-rose-50 p-3 text-sm text-rose-800"
                >
                    {{ error }}
                </p>
                <p
                    v-if="mensaje"
                    role="status"
                    class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800"
                >
                    {{ mensaje }}
                </p>
                <div v-if="estado" class="grid gap-3 md:grid-cols-4">
                    <div
                        v-for="item in [
                            {
                                label: 'PHP SOAP',
                                ok: estado.configuracion.soap,
                            },
                            {
                                label: 'Token piloto',
                                ok: estado.configuracion.token,
                            },
                            {
                                label: 'Código sistema',
                                ok: estado.configuracion.codigo_sistema,
                            },
                        ]"
                        :key="item.label"
                        class="rounded-lg border p-3 text-sm"
                    >
                        <span class="block text-muted-foreground">{{
                            item.label
                        }}</span
                        ><strong
                            :class="
                                item.ok ? 'text-emerald-700' : 'text-rose-700'
                            "
                            >{{ item.ok ? 'Listo' : 'Pendiente' }}</strong
                        >
                    </div>
                    <label class="text-sm font-medium"
                        >Punto de venta<select
                            v-model.number="puntoId"
                            class="company-select mt-1"
                        >
                            <option
                                v-for="item in estado.puntos"
                                :key="item.id"
                                :value="item.id"
                            >
                                {{ item.sucursal }} · Punto {{ item.codigo }} ·
                                {{ item.nombre }}
                            </option>
                        </select></label
                    >
                </div>
                <div v-if="punto" class="grid gap-3 md:grid-cols-3">
                    <div class="rounded-lg border p-3 text-sm">
                        CUIS V3 piloto:
                        <strong
                            :class="
                                punto.cuis_vigente
                                    ? 'text-emerald-700'
                                    : 'text-rose-700'
                            "
                            >{{
                                punto.cuis_vigente ? 'vigente' : 'pendiente'
                            }}</strong
                        >
                    </div>
                    <div class="rounded-lg border p-3 text-sm">
                        CUFD V3 piloto:
                        <strong
                            :class="
                                punto.cufd_vigente
                                    ? 'text-emerald-700'
                                    : 'text-amber-700'
                            "
                            >{{
                                punto.cufd_vigente ? 'vigente' : 'pendiente'
                            }}</strong
                        ><span
                            v-if="punto.cufd_vigencia"
                            class="block text-xs text-muted-foreground"
                            >Hasta {{ punto.cufd_vigencia }}</span
                        >
                    </div>
                    <div class="rounded-lg border p-3 text-sm">
                        Catálogos con cinco respuestas exitosas:
                        <strong
                            >{{
                                punto.catalogos.filter(
                                    (catalogo) => catalogo.exitosas >= 5,
                                ).length
                            }}/{{ estado?.catalogos_requeridos ?? 0 }}</strong
                        >
                    </div>
                </div>
                <div v-if="punto" class="flex flex-wrap gap-2">
                    <Button
                        :disabled="Boolean(ejecutando) || !punto.cuis_vigente"
                        @click="solicitarCufd"
                        >{{
                            ejecutando === 'cufd'
                                ? 'Solicitando...'
                                : 'Solicitar CUFD'
                        }}</Button
                    >
                    <Button
                        variant="outline"
                        :disabled="Boolean(ejecutando) || !punto.cuis_vigente"
                        @click="sincronizar"
                        >{{
                            ejecutando === 'catalogos'
                                ? 'Sincronizando...'
                                : 'Sincronizar catálogos'
                        }}</Button
                    >
                    <a
                        class="inline-flex items-center rounded-md border px-4 py-2 text-sm"
                        href="/facturacion/cuis"
                        >Gestionar CUIS</a
                    >
                </div>
            </section>

            <section v-if="estado" class="company-panel space-y-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold">
                            Primera etapa · Casa Matriz
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Cinco respuestas exitosas por catálogo para los
                            puntos 0 y 1. La secuencia se detiene si SIAT
                            observa una ronda.
                        </p>
                    </div>
                    <div class="flex gap-2">
                        <Button
                            :disabled="
                                Boolean(ejecutando) ||
                                matriz.some((item) => !item?.cuis_vigente) ||
                                matriz.every(
                                    (item) =>
                                        item && rondasPendientes(item) === 0,
                                )
                            "
                            @click="ejecutarMatriz"
                            >{{
                                ejecutando === 'lote'
                                    ? 'Ejecutando...'
                                    : 'Ejecutar rondas pendientes'
                            }}</Button
                        ><Button
                            v-if="ejecutando === 'lote'"
                            variant="outline"
                            @click="detener = true"
                            >Detener tras esta ronda</Button
                        >
                    </div>
                </div>
                <p
                    v-if="progreso"
                    role="status"
                    class="text-sm font-semibold text-emerald-700"
                >
                    {{ progreso }}
                </p>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b">
                                <th class="p-2">Catálogo</th>
                                <th class="p-2">Punto 0</th>
                                <th class="p-2">Punto 1</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="catalogo in matriz[0]?.catalogos ?? []"
                                :key="catalogo.tipo"
                                class="border-b"
                            >
                                <td class="p-2">
                                    {{ catalogo.tipo.replaceAll('_', ' ') }}
                                </td>
                                <td
                                    class="p-2"
                                    :class="
                                        catalogo.exitosas >= 5
                                            ? 'text-emerald-700'
                                            : 'text-amber-700'
                                    "
                                >
                                    {{ catalogo.exitosas }}/5
                                </td>
                                <td
                                    class="p-2"
                                    :class="
                                        (matriz[1]?.catalogos.find(
                                            (item) =>
                                                item.tipo === catalogo.tipo,
                                        )?.exitosas ?? 0) >= 5
                                            ? 'text-emerald-700'
                                            : 'text-amber-700'
                                    "
                                >
                                    {{
                                        matriz[1]?.catalogos.find(
                                            (item) =>
                                                item.tipo === catalogo.tipo,
                                        )?.exitosas ?? 0
                                    }}/5
                                </td>
                            </tr>
                            <tr v-if="!matriz[0] || !matriz[1]">
                                <td colspan="3" class="p-3 text-amber-700">
                                    Falta el punto 0 o 1 de Casa Matriz.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="company-panel p-5">
                <h2 class="text-lg font-semibold">Secuencia de prueba</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Ejecuta cada caso en el punto seleccionado y actualiza el
                    estado para ver la evidencia local. La aceptación final se
                    comprueba en el seguimiento de SIAT.
                </p>
                <ol class="mt-4 grid gap-3 md:grid-cols-2">
                    <li
                        v-for="paso in [
                            {
                                titulo: '1. Catálogos',
                                detalle:
                                    'Sincroniza y revisa los resultados de los ocho catálogos.',
                                href: '/facturacion/sincronizaciones-siat',
                                accion: 'Ver sincronización',
                            },
                            {
                                titulo: '2. Emisión en línea',
                                detalle:
                                    'Emite una factura real de prueba en el piloto y conserva su CUF y código de recepción.',
                                href: '/facturacion/facturas/nueva',
                                accion: 'Nueva factura',
                            },
                            {
                                titulo: '3. Consulta, anulación y reversión',
                                detalle:
                                    'Consulta la factura en SIAT, anúlala y revierte la anulación desde su detalle.',
                                href: '/facturacion/facturas',
                                accion: 'Ver facturas',
                            },
                            {
                                titulo: '4. Contingencia y paquete',
                                detalle:
                                    'Abre un evento, emite fuera de línea, ciérralo y procesa su recuperación.',
                                href: '/facturacion/eventos-significativos',
                                accion: 'Ver eventos',
                            },
                        ]"
                        :key="paso.titulo"
                        class="rounded-lg border p-4"
                    >
                        <h3 class="font-semibold">{{ paso.titulo }}</h3>
                        <p class="my-2 text-sm text-muted-foreground">
                            {{ paso.detalle }}
                        </p>
                        <a
                            :href="paso.href"
                            class="text-sm font-semibold text-emerald-700 underline"
                            >{{ paso.accion }}</a
                        >
                    </li>
                </ol>
            </section>

            <section v-if="estado" class="company-panel p-5">
                <h2 class="text-lg font-semibold">
                    Evidencia registrada en V3 piloto
                </h2>
                <div class="mt-3 grid gap-3 text-sm md:grid-cols-4">
                    <div class="rounded-lg border p-3">
                        Emisiones en línea:
                        <strong>{{
                            estado.evidencia.emisiones_en_linea
                        }}</strong>
                    </div>
                    <div class="rounded-lg border p-3">
                        Anulaciones:
                        <strong>{{ estado.evidencia.anulaciones }}</strong>
                    </div>
                    <div class="rounded-lg border p-3">
                        Reversiones:
                        <strong>{{ estado.evidencia.reversiones }}</strong>
                    </div>
                    <div class="rounded-lg border p-3">
                        Eventos SIAT:
                        <strong>{{ estado.evidencia.eventos }}</strong>
                    </div>
                </div>
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="border-b">
                                <th class="p-2">Factura</th>
                                <th class="p-2">Punto</th>
                                <th class="p-2">Estado</th>
                                <th class="p-2">CUF</th>
                                <th class="p-2">Recepción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="factura in estado.evidencia
                                    .ultimas_facturas"
                                :key="factura.id"
                                class="border-b"
                            >
                                <td class="p-2">{{ factura.numero }}</td>
                                <td class="p-2">
                                    {{
                                        estado.puntos.find(
                                            (item) =>
                                                item.id ===
                                                factura.punto_venta_id,
                                        )?.codigo ?? '-'
                                    }}
                                </td>
                                <td class="p-2">{{ factura.estado }}</td>
                                <td
                                    class="max-w-64 p-2 font-mono text-xs break-all"
                                >
                                    {{ factura.cuf || '-' }}
                                </td>
                                <td class="p-2 font-mono text-xs break-all">
                                    {{ factura.codigo_recepcion || '-' }}
                                </td>
                            </tr>
                            <tr
                                v-if="!estado.evidencia.ultimas_facturas.length"
                            >
                                <td
                                    class="p-3 text-muted-foreground"
                                    colspan="5"
                                >
                                    Todavía no hay facturas V3 piloto.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </ModulePageLayout>
</template>
