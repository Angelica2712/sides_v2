/**
 * Picking de un lote de Batch Picking (resources/views/batch/picking.blade.php).
 *
 * Mismo flujo que el legacy de mastranto (admin/picking/alcabala/showLote): se escanea un
 * producto, si tiene varios lotes pendientes se elige cuál (sugerido el que vence primero),
 * se confirma si se recogió todo o se indica la cantidad, y el servidor la reparte entre los
 * pedidos por antigüedad.
 *
 * Con la guía por voz (sides_cfg.pickingVoz) la voz dice la ubicación y las unidades del primer
 * producto por marcar; al escanearlo se cuenta unidad por unidad (sin el «¿recogiste todo?») y al
 * completarlas avisa que están listas, se guarda solo y anuncia el siguiente.
 */
import { lector, sonido } from './lector';
import { escaneadas, guiaVoz, indicacion, unidades } from './voz';

export default function batchPicking({ productos, urls, voz = false }) {
    return {
        ...lector(),
        ...guiaVoz(voz),
        productos,
        // Con la guía por voz se escanea unidad por unidad (aunque el despachador la silencie).
        conteo: Boolean(voz),
        // Se está contando el producto actual unidad por unidad.
        contando: false,
        lectura: '',
        mensaje: '',
        tipoMensaje: 'error',
        opcionesLote: [],
        loteElegido: null,
        actual: null,
        cantidad: 0,
        errorCantidad: '',
        guardando: false,

        get pendientes() {
            return this.productos.filter((producto) => !producto.tocado);
        },
        get listo() {
            return this.pendientes.length === 0;
        },
        get ordenados() {
            // Pendientes arriba; dentro de cada grupo se respeta el orden del servidor.
            return [...this.pendientes, ...this.productos.filter((producto) => producto.tocado)];
        },
        get unidadesRequeridas() {
            return this.productos.reduce((total, producto) => total + producto.requerido, 0);
        },
        get unidadesPickeadas() {
            return this.productos.reduce((total, producto) => total + (producto.tocado ? producto.pickeado : 0), 0);
        },
        /** El primero por marcar, el que anuncia la voz. */
        get siguiente() {
            return this.pendientes[0] ?? null;
        },
        get progreso() {
            return this.productos.length ? Math.round(((this.productos.length - this.pendientes.length) / this.productos.length) * 100) : 100;
        },

        init() {
            this.iniciarLector();
            this.$watch('siguiente?.clave', () => {
                if (!this.contando) this.anunciar();
            });
            this.anunciar();
        },

        /** Dice dónde está el primero por marcar y cuántas unidades escanear. */
        anunciar() {
            if (this.siguiente) {
                this.decir(indicacion(this.siguiente.ubicacion, this.siguiente.requerido));
            } else if (this.productos.length) {
                this.decir('Lote completo. Ya puedes terminar el picking del lote.');
            }
        },

        normalizar(codigo) {
            return String(codigo ?? '').trim().replace(/^0+/, '');
        },

        leer() {
            const codigo = this.normalizar(this.lectura);
            this.lectura = '';
            if (!codigo) return;

            if (this.contando) {
                if (this.normalizar(this.actual.barra) === codigo || this.normalizar(this.actual.codprod) === codigo) {
                    return this.contarUnidad();
                }
                return this.avisar(`Ese no es ${this.actual.desprod}. Escanea sus unidades o guarda la cantidad.`);
            }

            const coincidencias = this.productos.filter(
                (producto) => this.normalizar(producto.barra) === codigo || this.normalizar(producto.codprod) === codigo,
            );
            if (coincidencias.length === 0) {
                return this.avisar(`El código ${codigo} no está en este lote.`, 'error', 'Ese código no está en este lote.');
            }

            const pendientes = coincidencias.filter((producto) => !producto.tocado);
            const candidatos = (pendientes.length ? pendientes : coincidencias)
                .slice()
                .sort((a, b) => (a.vence || '9999').localeCompare(b.vence || '9999'));

            this.mensaje = '';
            sonido.exito();
            if (candidatos.length > 1) {
                this.opcionesLote = candidatos;
                this.loteElegido = candidatos[0].clave;
                this.$refs.elegirLote.showModal();
                return;
            }

            this.preguntar(candidatos[0]);
        },

        confirmarLote() {
            const producto = this.opcionesLote.find((opcion) => opcion.clave === this.loteElegido);
            this.$refs.elegirLote.close();
            if (producto) this.preguntar(producto);
        },

        preguntar(producto) {
            this.actual = producto;
            if (this.conteo) {
                // El escaneo que lo trajo es la primera unidad.
                this.contando = true;
                this.cantidad = 1;
                this.mensaje = '';
                this.decirConteo();
                this.$nextTick(() => this.$refs.guardarConteo?.focus());
                return;
            }
            this.$refs.confirmar.showModal();
        },

        /** Un escaneo más del producto que se está contando. */
        contarUnidad() {
            const total = this.actual.requerido;
            if (this.cantidad >= total) {
                return this.avisar(`Ya escaneaste las ${total} unidades.`);
            }
            this.cantidad = (Number(this.cantidad) || 0) + 1;
            sonido.exito();
            this.decirConteo();
        },

        /** Dice cuántas lleva; al completar avisa que están listas y guarda. */
        decirConteo() {
            const total = this.actual.requerido;
            if (this.cantidad >= total) {
                this.decir(`${escaneadas(this.cantidad, total)}. ${total === 1 ? 'Unidad lista' : 'Unidades listas'}.`, { interrumpir: true, repetible: false });
                this.guardarConteo(true);
                return;
            }
            this.decir(escaneadas(this.cantidad, total), { interrumpir: true, repetible: false });
        },

        async guardarConteo(listasDichas = false) {
            const cantidad = Number(this.cantidad);
            if (!Number.isInteger(cantidad) || cantidad < 0 || cantidad > this.actual.requerido) {
                return this.avisar(`La cantidad debe estar entre 0 y ${this.actual.requerido}.`);
            }
            if (await this.guardar(this.actual, cantidad, listasDichas)) {
                this.contando = false;
                this.anunciar();
            }
        },

        cancelarConteo() {
            this.contando = false;
            this.cantidad = 0;
            this.$nextTick(() => this.$refs.lectura?.focus());
        },

        completo() {
            this.$refs.confirmar.close();
            this.guardar(this.actual, this.actual.requerido);
        },

        indicarCantidad(producto) {
            this.actual = producto;
            this.cantidad = producto.tocado ? producto.pickeado : producto.requerido;
            this.errorCantidad = '';
            if (this.$refs.confirmar.open) this.$refs.confirmar.close();
            this.$refs.editar.showModal();
            this.$nextTick(() => this.$refs.campoCantidad.select());
        },

        sumar(unidades) {
            this.cantidad = Math.min(Math.max((Number(this.cantidad) || 0) + unidades, 0), this.actual.requerido);
        },

        async guardarEdicion() {
            const cantidad = Number(this.cantidad);
            if (!Number.isInteger(cantidad) || cantidad < 0 || cantidad > this.actual.requerido) {
                this.errorCantidad = `La cantidad debe estar entre 0 y ${this.actual.requerido}.`;
                return;
            }
            this.$refs.editar.close();
            await this.guardar(this.actual, cantidad);
        },

        async guardar(producto, cantidad, listasDichas = false) {
            if (this.guardando) return false;
            this.guardando = true;
            try {
                const { data } = await window.axios.post(urls.cantidad, { producto: producto.clave, cantidad });
                Object.assign(producto, data);
                this.avisar(`${producto.desprod}: ${data.pickeado} de ${data.requerido}.`, 'exito', listasDichas
                    ? null
                    : (data.pickeado >= data.requerido
                        ? `${data.requerido === 1 ? 'Unidad lista' : 'Unidades listas'}.`
                        : `Guardadas ${data.pickeado} de ${unidades(data.requerido)}.`));
                if (this.listo) {
                    this.$nextTick(() => this.$refs.terminar.showModal());
                }
                return true;
            } catch (error) {
                this.avisar(error.response?.data?.mensaje ?? 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.');
                return false;
            } finally {
                this.guardando = false;
                this.$nextTick(() => this.$refs.lectura?.focus());
            }
        },

        /** hablado: lo que dice la voz (por defecto el mismo texto en los errores; null = nada). */
        avisar(texto, tipo = 'error', hablado = undefined) {
            this.mensaje = texto;
            this.tipoMensaje = tipo;
            tipo === 'exito' ? sonido.exito() : sonido.error();
            const frase = hablado === undefined ? (tipo === 'error' ? texto : null) : hablado;
            if (frase) {
                this.decir(frase, { interrumpir: tipo === 'error', repetible: false });
            }
        },
    };
}
