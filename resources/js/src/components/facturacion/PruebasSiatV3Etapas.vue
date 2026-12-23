<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { apiClient } from '@/src/services/apiClient';
import { facturacionService } from '@/src/services/facturacionService';
import { computed, onMounted, ref } from 'vue';

type Punto = {
    id: number;
    sucursal_id: number;
    codigo_sucursal: number;
    codigo: number;
    cuis_vigente: boolean;
    cufd_vigente: boolean;
    evento_activo: boolean;
    cufd_solicitados: number;
    emisiones_prueba: number;
    anulaciones_prueba: number;
    reversiones_prueba: number;
};
type Factura = {
    id: number;
    punto_venta_id: number;
    numero: number;
    cuf: string | null;
    codigo_recepcion: string | null;
    estado: string;
    anulada: boolean;
    revertida: boolean;
};
type Cliente = {
    id: number;
    nombre: string;
    razon_social: string | null;
    nit_ci: string;
};
type Articulo = {
    id: number;
    nombre: string;
    descripcion: string | null;
    codigo_generico: string | null;
    codigo_actividad_economica: string;
    codigo_producto_sin: string | number;
    codigo_unidad_medida_siat: string | number;
    precio_base: number;
};
type Catalogo = { codigo_clasificador: string; descripcion: string };
type Estado = {
    origen_prueba: string;
    puntos: Punto[];
    preparacion: {
        clientes: Cliente[];
        articulos: Articulo[];
        metodos_pago: Catalogo[];
        motivos_anulacion: Catalogo[];
    };
    evidencia: { facturas_prueba: Factura[] };
};
type Etapa = 'cufd' | 'emision' | 'anulacion' | 'reversion';

const estado = ref<Estado | null>(null);
const clienteId = ref<number | ''>('');
const articuloId = ref<number | ''>('');
const metodoPago = ref('');
const motivoAnulacion = ref('');
const precio = ref<number | ''>('');
const ejecutando = ref<Etapa | null>(null);
const detener = ref(false);
const progreso = ref('');
const error = ref('');
const mensaje = ref('');
const cargando = ref(false);

const matriz = computed(() =>
    [0, 1].map((codigo) =>
        estado.value?.puntos.find(
            (punto) => punto.codigo_sucursal === 0 && punto.codigo === codigo,
        ),
    ),
);
const articulo = computed(() =>
    estado.value?.preparacion.articulos.find(
        (item) => item.id === Number(articuloId.value),
    ),
);
const etapas: {
    key: Etapa;
    numero: number;
    nombre: string;
    meta: number;
    campo: keyof Punto;
}[] = [
    {
        key: 'cufd',
        numero: 11,
        nombre: 'Obtención CUFD',
        meta: 10,
        campo: 'cufd_solicitados',
    },
    {
        key: 'emision',
        numero: 12,
        nombre: 'Emisión individual',
        meta: 12,
        campo: 'emisiones_prueba',
    },
    {
        key: 'anulacion',
        numero: 15,
        nombre: 'Anulación',
        meta: 12,
        campo: 'anulaciones_prueba',
    },
    {
        key: 'reversion',
        numero: 16,
        nombre: 'Reversión',
        meta: 12,
        campo: 'reversiones_prueba',
    },
];

const actualizar = async () => {
    const response = await apiClient.get<Estado>(
        '/api/facturacion/pruebas-siat-v3/estado',
    );
    estado.value = response.data;
};
const cargar = async () => {
    cargando.value = true;
    error.value = '';
    try {
        await actualizar();
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'No se pudo consultar el estado del piloto.';
    } finally {
        cargando.value = false;
    }
};

const comprobante = (factura: Factura) =>
    `Factura ${factura.numero} (CUF ${factura.cuf ?? 'pendiente'})`;
const datosFactura = (punto: Punto) => {
    if (
        !estado.value ||
        !clienteId.value ||
        !articulo.value ||
        !metodoPago.value ||
        !precio.value ||
        precio.value <= 0
    ) {
        throw new Error(
            'Selecciona cliente de prueba sin correo, producto homologado, pago y precio válido.',
        );
    }
    const producto = articulo.value;
    return {
        origen: estado.value.origen_prueba,
        referencia_externa: `SIATV3-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
        observacion: 'Prueba de emisión individual SIAT V3 piloto',
        cliente_id: Number(clienteId.value),
        sucursal_id: punto.sucursal_id,
        punto_venta_id: punto.id,
        codigo_metodo_pago: metodoPago.value,
        detalles: [
            {
                articulo_id: producto.id,
                actividad_economica: String(
                    producto.codigo_actividad_economica,
                ),
                codigo_producto_sin: Number(producto.codigo_producto_sin),
                codigo_producto:
                    producto.codigo_generico || String(producto.id),
                descripcion: producto.descripcion || producto.nombre,
                cantidad: 1,
                unidad_medida: Number(producto.codigo_unidad_medida_siat),
                precio_unitario: Number(precio.value),
                monto_descuento: 0,
            },
        ],
    };
};

const ejecutar = async (etapa: Etapa) => {
    const puntos = matriz.value;
    if (puntos.some((punto) => !punto || !punto.cuis_vigente)) {
        error.value =
            'Casa Matriz necesita los puntos 0 y 1 con CUIS V3 vigente.';
        return;
    }
    if (etapa === 'emision') {
        try {
            datosFactura(puntos[0]!);
        } catch (cause) {
            error.value =
                cause instanceof Error
                    ? cause.message
                    : 'Faltan datos para emitir.';
            return;
        }
        if (puntos.some((punto) => !punto?.cufd_vigente)) {
            error.value = 'Obtén primero un CUFD vigente para ambos puntos.';
            return;
        }
        if (puntos.some((punto) => punto?.evento_activo)) {
            error.value =
                'Cierra la contingencia activa antes de emitir facturas individuales.';
            return;
        }
    }
    if (etapa === 'anulacion' && !motivoAnulacion.value) {
        error.value = 'Selecciona un motivo de anulación SIAT.';
        return;
    }
    ejecutando.value = etapa;
    detener.value = false;
    error.value = '';
    mensaje.value = '';
    try {
        for (const punto of puntos) {
            if (!punto || detener.value) break;
            const definicion = etapas.find((item) => item.key === etapa)!;
            const pendientes = Math.max(
                0,
                definicion.meta - Number(punto[definicion.campo]),
            );
            const candidatas =
                estado.value?.evidencia.facturas_prueba.filter(
                    (factura) =>
                        factura.punto_venta_id === punto.id &&
                        (etapa === 'anulacion'
                            ? factura.estado === 'emitida' &&
                              !factura.anulada &&
                              !factura.revertida
                            : factura.estado === 'anulada' &&
                              factura.anulada &&
                              !factura.revertida),
                ) ?? [];
            if (
                (etapa === 'anulacion' || etapa === 'reversion') &&
                candidatas.length < pendientes
            ) {
                throw new Error(
                    `Punto ${punto.codigo}: faltan facturas de prueba disponibles para ${definicion.nombre.toLowerCase()}.`,
                );
            }
            for (let indice = 0; indice < pendientes; indice++) {
                if (detener.value) break;
                progreso.value = `${definicion.nombre} · punto ${punto.codigo} · ${Number(punto[definicion.campo]) + indice + 1}/${definicion.meta}`;
                if (etapa === 'cufd') {
                    const response = await facturacionService.createCufd({
                        sucursal_id: punto.sucursal_id,
                        punto_venta_id: punto.id,
                        forzar_nuevo: true,
                    });
                    if (!response.data.codigo_interno || !response.data.codigo)
                        throw new Error(
                            'SIAT no devolvió un CUFD V3 utilizable.',
                        );
                } else if (etapa === 'emision') {
                    const response =
                        await facturacionService.emitirFacturaDirecta(
                            datosFactura(punto),
                        );
                    const factura = response.data;
                    if (
                        factura.estado_factura !== 'emitida' ||
                        !factura.codigo_recepcion
                    ) {
                        throw new Error(
                            `SIAT no aceptó la emisión: ${String(factura.descripcion_estado ?? 'revisa la factura en el listado')}`,
                        );
                    }
                } else if (etapa === 'anulacion') {
                    const factura = candidatas[indice];
                    const response = await facturacionService.anularFactura(
                        factura.id,
                        { codigo_motivo_anulacion: motivoAnulacion.value },
                    );
                    if (response.data.estado_factura !== 'anulada')
                        throw new Error(
                            `SIAT no confirmó la anulación de ${comprobante(factura)}.`,
                        );
                } else {
                    const factura = candidatas[indice];
                    const response =
                        await facturacionService.revertirAnulacionFactura(
                            factura.id,
                        );
                    if (
                        response.data.estado_factura !== 'emitida' ||
                        !response.data.anulacion_revertida_at
                    ) {
                        throw new Error(
                            `SIAT no confirmó la reversión de ${comprobante(factura)}.`,
                        );
                    }
                }
                try {
                    await actualizar();
                } catch {
                    throw new Error(
                        'La solicitud pudo haberse completado en SIAT, pero no se pudo actualizar el conteo. Actualiza el estado antes de reintentar.',
                    );
                }
            }
        }
        mensaje.value = detener.value
            ? 'Tanda detenida. Puedes reanudarla con el mismo botón.'
            : 'Tanda terminada. Compara los conteos con el seguimiento SIAT.';
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'La tanda se detuvo por un error.';
    } finally {
        progreso.value = '';
        ejecutando.value = null;
        try {
            await actualizar();
        } catch {
            /* Conserva el error de la operación. */
        }
    }
};

onMounted(cargar);
</script>

<template>
    <section class="company-panel space-y-5 p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">Etapas 11, 12, 15 y 16</h2>
                <p class="text-sm text-muted-foreground">
                    Casa Matriz · puntos 0 y 1. Cada botón ejecuta solo los
                    casos pendientes de su etapa.
                </p>
            </div>
            <Button
                variant="outline"
                :disabled="cargando || Boolean(ejecutando)"
                @click="cargar"
                >Actualizar conteos</Button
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
        <p
            v-if="progreso"
            role="status"
            class="rounded-lg bg-sky-50 p-3 text-sm font-semibold text-sky-800"
        >
            {{ progreso }}
        </p>
        <div v-if="estado" class="grid gap-3 md:grid-cols-2">
            <label class="text-sm font-medium"
                >Cliente de prueba sin correo<select
                    v-model.number="clienteId"
                    class="company-select mt-1"
                >
                    <option value="">Selecciona un cliente</option>
                    <option
                        v-for="cliente in estado.preparacion.clientes"
                        :key="cliente.id"
                        :value="cliente.id"
                    >
                        {{ cliente.razon_social || cliente.nombre }} ·
                        {{ cliente.nit_ci }}
                    </option>
                </select></label
            >
            <label class="text-sm font-medium"
                >Producto homologado<select
                    v-model.number="articuloId"
                    class="company-select mt-1"
                    @change="precio = articulo?.precio_base ?? ''"
                >
                    <option value="">Selecciona un producto</option>
                    <option
                        v-for="producto in estado.preparacion.articulos"
                        :key="producto.id"
                        :value="producto.id"
                    >
                        {{ producto.nombre }} · Bs {{ producto.precio_base }}
                    </option>
                </select></label
            >
            <label class="text-sm font-medium"
                >Método de pago<select
                    v-model="metodoPago"
                    class="company-select mt-1"
                >
                    <option value="">Selecciona un método</option>
                    <option
                        v-for="metodo in estado.preparacion.metodos_pago"
                        :key="metodo.codigo_clasificador"
                        :value="metodo.codigo_clasificador"
                    >
                        {{ metodo.descripcion }}
                    </option>
                </select></label
            >
            <label class="text-sm font-medium"
                >Precio de prueba (Bs)<input
                    v-model.number="precio"
                    class="company-input mt-1"
                    type="number"
                    min="0.01"
                    step="0.01"
            /></label>
            <label class="text-sm font-medium md:col-span-2"
                >Motivo para anular<select
                    v-model="motivoAnulacion"
                    class="company-select mt-1"
                >
                    <option value="">Selecciona un motivo</option>
                    <option
                        v-for="motivo in estado.preparacion.motivos_anulacion"
                        :key="motivo.codigo_clasificador"
                        :value="motivo.codigo_clasificador"
                    >
                        {{ motivo.descripcion }}
                    </option>
                </select></label
            >
        </div>
        <p class="text-xs text-muted-foreground">
            El cliente de prueba debe tener un documento válido y no tener
            correo. Las emisiones usan el producto y precio elegidos; SIAT
            recibe cada solicitud en piloto. Las etapas 13 y 14 quedan
            pendientes.
        </p>
        <div v-if="estado" class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b">
                        <th class="p-2">Etapa</th>
                        <th class="p-2">Punto 0</th>
                        <th class="p-2">Punto 1</th>
                        <th class="p-2">Acción</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="etapa in etapas"
                        :key="etapa.key"
                        class="border-b"
                    >
                        <th class="p-2 font-medium">
                            {{ etapa.numero }} · {{ etapa.nombre }}
                        </th>
                        <td class="p-2">
                            {{
                                matriz[0]
                                    ? Math.min(
                                          Number(matriz[0][etapa.campo]),
                                          etapa.meta,
                                      )
                                    : 0
                            }}/{{ etapa.meta }}
                        </td>
                        <td class="p-2">
                            {{
                                matriz[1]
                                    ? Math.min(
                                          Number(matriz[1][etapa.campo]),
                                          etapa.meta,
                                      )
                                    : 0
                            }}/{{ etapa.meta }}
                        </td>
                        <td class="p-2">
                            <Button
                                size="sm"
                                :disabled="
                                    Boolean(ejecutando) ||
                                    matriz.some(
                                        (punto) => !punto?.cuis_vigente,
                                    ) ||
                                    matriz.every(
                                        (punto) =>
                                            punto &&
                                            Number(punto[etapa.campo]) >=
                                                etapa.meta,
                                    )
                                "
                                @click="ejecutar(etapa.key)"
                                >{{
                                    ejecutando === etapa.key
                                        ? 'Ejecutando...'
                                        : 'Ejecutar pendientes'
                                }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Button v-if="ejecutando" variant="outline" @click="detener = true"
            >Detener después de la solicitud actual</Button
        >
        <p
            v-if="
                estado &&
                (!estado.preparacion.clientes.length ||
                    !estado.preparacion.articulos.length)
            "
            class="text-sm text-amber-700"
        >
            Para emitir necesitas un
            <a href="/facturacion/clientes" class="underline"
                >cliente sin correo</a
            >
            y un
            <a href="/facturacion/productos" class="underline"
                >producto homologado</a
            >
            con precio positivo.
        </p>
        <details
            v-if="estado?.evidencia.facturas_prueba.length"
            class="rounded-lg border p-4 text-sm"
        >
            <summary class="cursor-pointer font-semibold">
                Ver facturas generadas para estas pruebas
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left">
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
                            v-for="factura in estado.evidencia.facturas_prueba"
                            :key="factura.id"
                            class="border-b"
                        >
                            <td class="p-2">{{ factura.numero }}</td>
                            <td class="p-2">
                                {{
                                    matriz.find(
                                        (punto) =>
                                            punto?.id ===
                                            factura.punto_venta_id,
                                    )?.codigo ?? '-'
                                }}
                            </td>
                            <td class="p-2">
                                {{
                                    factura.revertida
                                        ? 'revertida'
                                        : factura.estado
                                }}
                            </td>
                            <td
                                class="max-w-52 p-2 font-mono text-xs break-all"
                            >
                                {{ factura.cuf || '-' }}
                            </td>
                            <td class="p-2 font-mono text-xs break-all">
                                {{ factura.codigo_recepcion || '-' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</template>
