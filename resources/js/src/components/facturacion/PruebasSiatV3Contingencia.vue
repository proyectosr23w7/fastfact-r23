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
};
type Evento = {
    id: number;
    etapa: number;
    tipo_prueba: 'evento' | 'paquete' | 'validacion';
    punto_venta_id: number;
    codigo_evento: string;
    estado: string;
    rango_fechas_invalido: boolean;
    cufd_valido: boolean;
    codigo_recepcion: string | null;
    facturas: number;
    paquetes: Paquete[];
};
type Paquete = {
    id: number;
    cantidad_facturas: number;
    codigo_recepcion: string | null;
    estado: string;
    validaciones: number;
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
    precio_base: number | string;
};
type Catalogo = { codigo_clasificador: string; descripcion: string };
type Estado = {
    puntos: Punto[];
    preparacion: {
        clientes: Cliente[];
        articulos: Articulo[];
        metodos_pago: Catalogo[];
    };
    evidencia: { eventos_prueba: Evento[] };
};
type Caso = { punto: Punto; codigo: string };

const codigos = ['1', '2', '3', '4'];
const descripciones: Record<string, string> = {
    '1': 'CORTE DEL SERVICIO DE INTERNET',
    '2': 'INACCESIBILIDAD AL SERVICIO WEB DE LA ADMINISTRACION TRIBUTARIA',
    '3': 'INGRESO A ZONAS SIN INTERNET POR DESPLIEGUE DE PUNTO DE VENTA EN VEHICULOS AUTOMOTORES',
    '4': 'VENTA EN LUGARES SIN INTERNET',
};
const estado = ref<Estado | null>(null);
const clienteId = ref<number | ''>('');
const articuloId = ref<number | ''>('');
const metodoPago = ref('');
const precio = ref<number | ''>('');
const ejecutando = ref('');
const detener = ref(false);
const progreso = ref('');
const error = ref('');
const mensaje = ref('');

const matriz = computed(() =>
    [0, 1].map((codigo) =>
        estado.value?.puntos.find(
            (punto) => punto.codigo_sucursal === 0 && punto.codigo === codigo,
        ),
    ),
);
const casos = computed(() =>
    codigos.flatMap((codigo) =>
        matriz.value
            .filter((punto): punto is Punto => Boolean(punto))
            .map((punto) => ({ punto, codigo })),
    ),
);
const articulo = computed(() =>
    estado.value?.preparacion.articulos.find(
        (item) => item.id === Number(articuloId.value),
    ),
);
const eventos = (etapa: number, caso: Caso) =>
    estado.value?.evidencia.eventos_prueba.filter(
        (item) =>
            item.etapa === etapa &&
            item.tipo_prueba === (etapa === 13 ? 'evento' : 'paquete') &&
            item.punto_venta_id === caso.punto.id &&
            item.codigo_evento === caso.codigo,
    ) ?? [];
const registrados = (caso: Caso) =>
    eventos(13, caso).filter((item) => Boolean(item.codigo_recepcion)).length;
const eventosValidacion = (punto: Punto) =>
    estado.value?.evidencia.eventos_prueba.filter(
        (item) => item.tipo_prueba === 'validacion' && item.punto_venta_id === punto.id,
    ) ?? [];
const paquete = (caso: Caso) =>
    eventos(14, caso)
        .flatMap((item) => item.paquetes)
        .find(
            (item) =>
                Boolean(item.codigo_recepcion) &&
                item.cantidad_facturas === (caso.punto.codigo === 0 ? 1 : 500),
        );
const paquetesEnviados = (punto: Punto) =>
    estado.value?.evidencia.eventos_prueba
        .filter((item) => item.tipo_prueba === 'paquete' && item.punto_venta_id === punto.id)
        .flatMap((item) => item.paquetes)
        .filter((item) => Boolean(item.codigo_recepcion)).length ?? 0;
const validacionesOriginales = (punto: Punto) =>
    estado.value?.evidencia.eventos_prueba
        .filter((item) => item.tipo_prueba === 'paquete' && item.punto_venta_id === punto.id)
        .flatMap((item) => item.paquetes)
        .filter((item) => item.codigo_recepcion && item.validaciones > 0).length ?? 0;
const validacionesNuevas = (punto: Punto) =>
    eventosValidacion(punto)
        .flatMap((item) => item.paquetes)
        .filter((item) => item.codigo_recepcion && item.validaciones > 0).length;
const validaciones = (punto: Punto) =>
    validacionesOriginales(punto) + validacionesNuevas(punto);
const fecha = () => new Date().toISOString();

const actualizar = async () => {
    const response = await apiClient.get<Estado>(
        '/api/facturacion/pruebas-siat-v3/estado',
    );
    estado.value = response.data;
};
const cargar = async () => {
    try {
        await actualizar();
    } catch (cause) {
        error.value =
            cause instanceof Error
                ? cause.message
                : 'No se pudo consultar el estado.';
    }
};
const asegurarPunto = async (caso: Caso) => {
    const punto = estado.value?.puntos.find(
        (item) => item.id === caso.punto.id,
    );
    if (!punto?.cuis_vigente)
        throw new Error(
            `PV ${caso.punto.codigo}: necesita un CUIS V3 vigente.`,
        );
    if (!punto.cufd_vigente) {
        progreso.value = `PV ${caso.punto.codigo}: solicitando CUFD V3 con codigoInterno`;
        const response = await facturacionService.createCufd({
            sucursal_id: caso.punto.sucursal_id,
            punto_venta_id: caso.punto.id,
            forzar_nuevo: true,
        });
        if (!response.data.codigo_interno)
            throw new Error('SIAT no devolvió un CUFD V3 con codigoInterno.');
        await actualizar();
    }
};
const crearEvento = async (caso: Caso, etapa: 13 | 14): Promise<number> => {
    if (
        estado.value?.puntos.find((item) => item.id === caso.punto.id)
            ?.evento_activo
    )
        throw new Error(
            `PV ${caso.punto.codigo}: ya hay una contingencia activa. Revísala antes de crear otro evento.`,
        );
    const response = etapa === 13
        ? await apiClient.post<{ id: number }>(
              '/api/facturacion/pruebas-siat-v3/eventos-etapa-13',
              {
                  sucursal_id: caso.punto.sucursal_id,
                  punto_venta_id: caso.punto.id,
                  codigo_evento: caso.codigo,
              },
          )
        : await facturacionService.createEvento({
              sucursal_id: caso.punto.sucursal_id,
              punto_venta_id: caso.punto.id,
              codigo_evento: caso.codigo,
              descripcion: descripciones[caso.codigo],
              fecha_inicio: fecha(),
              observacion_interna: `SIAT_V3_ETAPA_${etapa}`,
          });
    await actualizar();
    return Number(response.data.id);
};
const cerrar = async (id: number) => {
    await facturacionService.closeEvento(id, { fecha_fin: fecha() });
    await actualizar();
};
const recuperar = async (id: number) => {
    await facturacionService.processRecoveryEvento(id);
    await actualizar();
};
const datosFactura = (caso: Caso, tipo: 'paquete' | 'validacion' = 'paquete') => {
    const producto = articulo.value;
    if (
        !clienteId.value ||
        !producto ||
        !metodoPago.value ||
        Number(precio.value) <= 0
    ) {
        throw new Error(
            'Selecciona cliente sin correo, producto homologado, método de pago y precio positivo.',
        );
    }
    return {
        origen: tipo === 'validacion' ? 'siat_v3_piloto_validacion' : 'siat_v3_piloto_paquete',
        referencia_externa: `SIATV3-${tipo === 'validacion' ? 'VAL' : 'P14'}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
        observacion: `Prueba SIAT V3 ${tipo} evento ${caso.codigo}`,
        cliente_id: Number(clienteId.value),
        sucursal_id: caso.punto.sucursal_id,
        punto_venta_id: caso.punto.id,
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
const ejecutar = async (clave: string, tarea: () => Promise<void>) => {
    if (ejecutando.value) return;
    ejecutando.value = clave;
    detener.value = false;
    error.value = '';
    mensaje.value = '';
    try {
        await actualizar();
        await tarea();
        mensaje.value = detener.value
            ? 'Tanda detenida. Puedes reanudarla.'
            : 'Operación terminada. Comprueba el avance en SIAT.';
    } catch (cause) {
        error.value =
            cause instanceof Error ? cause.message : 'La operación se detuvo.';
    } finally {
        progreso.value = '';
        ejecutando.value = '';
        try {
            await actualizar();
        } catch {
            /* Conserva el error. */
        }
    }
};

const ejecutarEventos = (caso: Caso) =>
    ejecutar(`13-${caso.punto.id}-${caso.codigo}`, async () => {
        await asegurarPunto(caso);
        while (registrados(caso) < 5 && !detener.value) {
            let pendiente = eventos(13, caso).find(
                (item) => !item.codigo_recepcion,
            );
            if (!pendiente) {
                const id = await crearEvento(caso, 13);
                pendiente = eventos(13, caso).find((item) => item.id === id);
            }
            if (!pendiente)
                throw new Error(
                    'El evento creado no aparece en el estado. Actualiza antes de continuar.',
                );
            progreso.value = `Etapa 13 · evento ${caso.codigo} · PV ${caso.punto.codigo} · ${registrados(caso) + 1}/5`;
            if (pendiente.rango_fechas_invalido) {
                await apiClient.post(
                    `/api/facturacion/pruebas-siat-v3/eventos/${pendiente.id}/reiniciar-fechas`,
                    {},
                );
                await actualizar();
                pendiente = eventos(13, caso).find((item) => item.id === pendiente?.id);
            }
            if (!pendiente)
                throw new Error('No se pudo consultar el evento corregido. Actualiza antes de continuar.');
            if (pendiente?.estado === 'activo_local') {
                // Inicio y fin se fijan en el servidor; DATETIME guarda segundos enteros.
                await new Promise((resolve) => setTimeout(resolve, 2200));
                await apiClient.post(
                    `/api/facturacion/pruebas-siat-v3/eventos/${pendiente.id}/cerrar-etapa-13`,
                    {},
                );
                await actualizar();
                // Deja margen para que SIAT no reciba un fin todavía futuro.
                await new Promise((resolve) => setTimeout(resolve, 3000));
            }
            if (!pendiente.codigo_recepcion) await recuperar(pendiente.id);
            if (
                !eventos(13, caso).find((item) => item.id === pendiente?.id)
                    ?.codigo_recepcion
            ) {
                throw new Error(
                    'SIAT no confirmó el registro del evento. Revisa su estado antes de reintentar.',
                );
            }
        }
    });

const ejecutarPaquete = (caso: Caso) =>
    ejecutar(`14-${caso.punto.id}-${caso.codigo}`, async () => {
        await asegurarPunto(caso);
        const objetivo = caso.punto.codigo === 0 ? 1 : 500;
        let evento: Evento | undefined = eventos(14, caso)[0];
        if (!evento) {
            const id = await crearEvento(caso, 14);
            evento = eventos(14, caso).find((item) => item.id === id);
        }
        if (!evento)
            throw new Error('El evento creado no aparece en el estado.');
        const eventoId = evento.id;
        if (evento.estado === 'activo_local' && !evento.cufd_valido) {
            if (evento.facturas > 0)
                throw new Error(
                    'El evento ya tiene facturas con un CUFD incompleto. Revisa el evento antes de continuar.',
                );
            progreso.value = `PV ${caso.punto.codigo}: reparando el CUFD del evento abierto`;
            await apiClient.post(
                `/api/facturacion/pruebas-siat-v3/eventos/${eventoId}/reparar-cufd`,
                {},
            );
            await actualizar();
            evento = eventos(14, caso).find((item) => item.id === eventoId);
            if (!evento?.cufd_valido)
                throw new Error(
                    'El evento aún no tiene un CUFD V3 con codigoInterno.',
                );
        }
        if (evento.facturas > objetivo)
            throw new Error(
                `El evento ya tiene ${evento.facturas} facturas; este caso requiere ${objetivo}.`,
            );
        if (evento.estado === 'activo_local') {
            let emitidas = evento.facturas;
            if (emitidas < objetivo) datosFactura(caso);
            while (emitidas < objetivo && !detener.value) {
                progreso.value = `Etapa 14 · evento ${caso.codigo} · PV ${caso.punto.codigo} · factura ${emitidas + 1}/${objetivo}`;
                const response = await facturacionService.emitirFacturaDirecta(
                    datosFactura(caso),
                );
                if (
                    Number(response.data.codigo_emision) !== 2 ||
                    response.data.estado_factura !== 'pendiente_envio'
                ) {
                    throw new Error(
                        'La factura no quedó registrada como emisión fuera de línea. Actualiza el estado antes de reintentar.',
                    );
                }
                emitidas++;
                if (emitidas % 25 === 0 || emitidas === objetivo) {
                    await actualizar();
                    emitidas =
                        eventos(14, caso).find((item) => item.id === eventoId)
                            ?.facturas ?? emitidas;
                }
            }
            if (detener.value) return;
            await actualizar();
            evento = eventos(14, caso).find((item) => item.id === eventoId);
            if (!evento)
                throw new Error(
                    'No se pudo consultar el evento después de emitir.',
                );
            if (evento.facturas !== objetivo)
                throw new Error(
                    `Hay ${evento.facturas}/${objetivo} facturas locales. No se cerró el evento.`,
                );
            await cerrar(evento.id);
        }
        evento = eventos(14, caso).find((item) => item.id === eventoId);
        if (!evento)
            throw new Error(
                'No se pudo consultar el evento después de cerrarlo.',
            );
        if (evento.facturas !== objetivo)
            throw new Error(
                `El evento está cerrado con ${evento.facturas}/${objetivo} facturas. Revisa el caso antes de recuperarlo.`,
            );
        if (!evento.paquetes.some((item) => item.codigo_recepcion)) {
            progreso.value = `Etapa 14 · enviando paquete del evento ${caso.codigo} · PV ${caso.punto.codigo}`;
            await recuperar(evento.id);
        }
        const enviado = eventos(14, caso)
            .find((item) => item.id === eventoId)
            ?.paquetes.find(
                (item) =>
                    item.codigo_recepcion &&
                    item.cantidad_facturas === objetivo,
            );
        if (!enviado)
            throw new Error(
                'SIAT no devolvió recepción de un paquete con la cantidad esperada.',
            );
    });

const validar = (punto: Punto) =>
    ejecutar(`validar-${punto.id}`, async () => {
        const caso = { punto, codigo: '1' };
        await asegurarPunto(caso);
        if (paquetesEnviados(punto) < 4)
            throw new Error(
                `PV ${punto.codigo}: envía primero los cuatro paquetes.`,
            );
        if (validacionesOriginales(punto) < 4)
            throw new Error(`PV ${punto.codigo}: primero deben confirmarse las cuatro validaciones de los paquetes originales.`);
        while (validacionesNuevas(punto) < 3 && !detener.value) {
            let pendiente = eventosValidacion(punto).find(
                (item) => !item.paquetes.some((paquete) => paquete.codigo_recepcion && paquete.validaciones > 0),
            );
            if (!pendiente) {
                datosFactura(caso, 'validacion');
                const response = await apiClient.post<{ id: number }>(
                    '/api/facturacion/pruebas-siat-v3/eventos-validacion',
                    { sucursal_id: punto.sucursal_id, punto_venta_id: punto.id },
                );
                await actualizar();
                pendiente = eventosValidacion(punto).find((item) => item.id === response.data.id);
            }
            if (!pendiente)
                throw new Error('El evento de validación no aparece en el estado. Actualiza antes de continuar.');
            const eventoId = pendiente.id;
            progreso.value = `Etapa 14 · paquete nuevo PV ${punto.codigo} · ${validacionesNuevas(punto) + 1}/3`;

            if (pendiente.estado === 'activo_local') {
                if (pendiente.facturas === 0) {
                    const response = await facturacionService.emitirFacturaDirecta(
                        datosFactura(caso, 'validacion'),
                    );
                    if (Number(response.data.codigo_emision) !== 2 || response.data.estado_factura !== 'pendiente_envio')
                        throw new Error('La factura del paquete nuevo no quedó pendiente de envío fuera de línea.');
                    await actualizar();
                }
                pendiente = eventosValidacion(punto).find((item) => item.id === eventoId);
                if (pendiente?.facturas !== 1)
                    throw new Error('El evento de validación debe tener exactamente una factura antes de cerrarlo.');
                if (detener.value) return;
                await apiClient.post(
                    `/api/facturacion/pruebas-siat-v3/eventos/${eventoId}/cerrar-validacion`,
                    {},
                );
                await actualizar();
                await new Promise((resolve) => setTimeout(resolve, 3000));
            }

            pendiente = eventosValidacion(punto).find((item) => item.id === eventoId);
            if (!pendiente)
                throw new Error('No se pudo consultar el evento antes de enviar el paquete nuevo.');
            if (pendiente.facturas !== 1)
                throw new Error('El paquete nuevo requiere exactamente una factura.');
            if (!pendiente.paquetes.some((item) => item.codigo_recepcion)) {
                progreso.value = `Etapa 14 · enviando paquete nuevo PV ${punto.codigo} · ${validacionesNuevas(punto) + 1}/3`;
                await recuperar(eventoId);
            }
            pendiente = eventosValidacion(punto).find((item) => item.id === eventoId);
            const paqueteNuevo = pendiente?.paquetes.find((item) => item.codigo_recepcion);
            if (!paqueteNuevo || paqueteNuevo.cantidad_facturas !== 1)
                throw new Error('SIAT no confirmó la recepción del paquete nuevo de una factura.');
            if (paqueteNuevo.validaciones === 0) {
                progreso.value = `Etapa 14 · validando paquete nuevo PV ${punto.codigo} · ${validacionesNuevas(punto) + 1}/3`;
                await apiClient.post(
                    `/api/facturacion/pruebas-siat-v3/paquetes/${paqueteNuevo.id}/validar`,
                    {},
                );
                await actualizar();
            }
            if (!eventosValidacion(punto).find((item) => item.id === eventoId)
                ?.paquetes.some((item) => item.codigo_recepcion && item.validaciones > 0))
                throw new Error('SIAT no confirmó la validación del paquete nuevo. Puedes reanudar este evento.');
        }
    });

onMounted(cargar);
</script>

<template>
    <section class="company-panel space-y-5 p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">
                    Etapas 13 y 14 · contingencia
                </h2>
                <p class="text-sm text-muted-foreground">
                    Casa Matriz · puntos 0 y 1 · eventos 1, 2, 3 y 4.
                </p>
            </div>
            <Button
                variant="outline"
                :disabled="Boolean(ejecutando)"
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
        <p class="text-sm text-muted-foreground">
            Etapa 13: cinco registros por código y punto. Etapa 14: un paquete
            por código y punto (PV 0: 1 factura; PV 1: 500 facturas) y siete
            validaciones por punto. Las tres validaciones adicionales de cada PV
            usan tres paquetes nuevos de una factura cada uno. Las facturas se crean en piloto y permanecen
            en la base de datos.
        </p>
        <div v-if="estado" class="grid gap-3 md:grid-cols-2">
            <label class="text-sm font-medium"
                >Cliente sin correo<select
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
                    @change="precio = Number(articulo?.precio_base ?? 0) || ''"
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
        </div>
        <div v-if="estado" class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b">
                        <th class="p-2">Evento</th>
                        <th class="p-2">PV</th>
                        <th class="p-2">Etapa 13</th>
                        <th class="p-2">Etapa 14</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="caso in casos"
                        :key="`${caso.codigo}-${caso.punto.id}`"
                        class="border-b"
                    >
                        <td class="p-2">{{ caso.codigo }}</td>
                        <td class="p-2">{{ caso.punto.codigo }}</td>
                        <td class="p-2">
                            <span class="mr-2"
                                >{{ Math.min(registrados(caso), 5) }}/5</span
                            ><Button
                                size="sm"
                                :disabled="
                                    Boolean(ejecutando) ||
                                    registrados(caso) >= 5
                                "
                                @click="ejecutarEventos(caso)"
                                >Registrar pendientes</Button
                            >
                        </td>
                        <td class="p-2">
                            <span class="mr-2">{{
                                paquete(caso)
                                    ? `${paquete(caso)?.cantidad_facturas}/${caso.punto.codigo === 0 ? 1 : 500}`
                                    : `${eventos(14, caso)[0]?.facturas ?? 0}/${caso.punto.codigo === 0 ? 1 : 500}`
                            }}</span
                            ><Button
                                size="sm"
                                :disabled="
                                    Boolean(ejecutando) ||
                                    Boolean(paquete(caso))
                                "
                                @click="ejecutarPaquete(caso)"
                                >{{
                                    eventos(14, caso)[0]
                                        ? 'Continuar paquete'
                                        : 'Preparar paquete'
                                }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="estado" class="grid gap-3 md:grid-cols-2">
            <div
                v-for="punto in matriz.filter((item): item is Punto =>
                    Boolean(item),
                )"
                :key="punto.id"
                class="rounded-lg border p-3 text-sm"
            >
                <strong
                    >Validaciones PV {{ punto.codigo }}:
                    {{ Math.min(validaciones(punto), 7) }}/7</strong
                >
                <p>Paquetes enviados: {{ paquetesEnviados(punto) }}/4</p>
                <p>Paquetes nuevos validados: {{ validacionesNuevas(punto) }}/3</p>
                <div class="mt-2">
                    <Button
                        size="sm"
                        :disabled="
                            Boolean(ejecutando) ||
                            paquetesEnviados(punto) < 4 ||
                            validacionesNuevas(punto) >= 3
                        "
                        @click="validar(punto)"
                        >Crear y validar paquetes nuevos</Button
                    >
                </div>
            </div>
        </div>
        <Button v-if="ejecutando" variant="outline" @click="detener = true"
            >Detener después de la solicitud actual</Button
        >
        <details
            v-if="estado?.evidencia.eventos_prueba.length"
            class="rounded-lg border p-4 text-sm"
        >
            <summary class="cursor-pointer font-semibold">
                Ver eventos y recepciones SIAT
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-b">
                            <th class="p-2">Etapa</th>
                            <th class="p-2">PV</th>
                            <th class="p-2">Evento</th>
                            <th class="p-2">Estado</th>
                            <th class="p-2">Facturas</th>
                            <th class="p-2">Recepción evento</th>
                            <th class="p-2">Recepción paquete</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="evento in estado.evidencia.eventos_prueba"
                            :key="evento.id"
                            class="border-b"
                        >
                            <td class="p-2">{{ evento.etapa }}{{ evento.tipo_prueba === 'validacion' ? ' · validación' : '' }}</td>
                            <td class="p-2">
                                {{
                                    matriz.find(
                                        (punto) =>
                                            punto?.id === evento.punto_venta_id,
                                    )?.codigo ?? '-'
                                }}
                            </td>
                            <td class="p-2">
                                {{ evento.codigo_evento }} · #{{ evento.id }}
                            </td>
                            <td class="p-2">{{ evento.estado }}</td>
                            <td class="p-2">{{ evento.facturas }}</td>
                            <td class="p-2 font-mono text-xs break-all">
                                {{ evento.codigo_recepcion || '-' }}
                            </td>
                            <td class="p-2 font-mono text-xs break-all">
                                {{
                                    evento.paquetes
                                        .map(
                                            (item) =>
                                                item.codigo_recepcion || '-',
                                        )
                                        .join(', ') || '-'
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
        <p class="text-xs text-muted-foreground">
            Ejecuta primero los registros de la etapa 13. En la etapa 14, cada
            caso puede reanudarse si se interrumpe. Compara los conteos locales
            con el seguimiento SIAT antes de continuar.
        </p>
    </section>
</template>
