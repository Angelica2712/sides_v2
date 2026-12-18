/**
 * Pantalla de picking (resources/views/picking/show.blade.php).
 *
 * Regla del legacy (sides_droactiva admin/picking/show.blade.php): se escanea el código de barras
 * y solo se acepta el SIGUIENTE producto pendiente, en el orden de recolección que manda el
 * servidor (sides_cfg.ordenPedSides). Un renglón está pendiente mientras cantdesp = -1.
 *
 * Con sides_cfg.pickingOrdenLibre se acepta cualquier producto pendiente: el escaneado (o el que
 * se toque en la lista de siguientes) pasa a ser el producto en curso. Sirve para recoger de una
 * vez todos los de una misma marca aunque en la lista queden separados.
 *
 * Con el Almacén 3D activo, el mapa va dentro de la pantalla: a cada producto la cámara va a su
 * ubicación (naranja) y una flecha lleva a la del producto que sigue (morado).
 *
 * Con sides_cfg.pickingVoz (guía por voz) una voz dice la ubicación y cuántas unidades escanear;
 * el despachador escanea unidad por unidad, la voz cuenta y al completar avisa que las unidades
 * están listas, se guarda solo y anuncia el renglón siguiente. Si falta mercancía, ajusta la
 * cantidad y guarda a mano como siempre.
 */
import { crearVisor } from './almacen-3d';
import { lector, sonido } from './lector';
import { describir, todas } from './ubicacion';
import { escaneadas, guiaVoz, indicacion, unidades } from './voz';

const CLAVE_MAPA = 'sidesPickingMapa';

export default function pickingPedido({ renglones, urls, requiereClave, ordenLibre = false, voz = false }) {
    // Visor 3D del almacén (fuera del estado de Alpine: three.js no soporta sus proxies).
    let visor = null;

    return {
        ...lector(),
        ...guiaVoz(voz),
        renglones,
        ordenLibre,
        // Con la guía por voz se escanea unidad por unidad (aunque el despachador la silencie).
        conteo: Boolean(voz),
        lectura: '',
        // Producto elegido fuera de orden (solo con ordenLibre); null = el primero pendiente.
        elegido: null,
        seleccionado: null,
        cantidad: 0,
        manual: false,
        clave: '',
        mensaje: '',
        tipoMensaje: 'error',
        guardando: false,
        // La voz ya dijo «unidades listas» del renglón que se está guardando.
        listasDichas: false,
        mensajeAlmacen: '',
        planoAlmacen: null,
        cargandoMapa: false,
        // En el mapa se está viendo el recorrido hasta el siguiente en vez del producto en curso.
        viendoRecorrido: false,
        // El mapa se ve salvo que el operario lo haya ocultado en este equipo.
        mapaVisible: (() => {
            try {
                return localStorage.getItem(CLAVE_MAPA) !== 'off';
            } catch {
                return true;
            }
        })(),

        get pendientes() {
            return this.renglones.filter((renglon) => renglon.cantdesp < 0);
        },
        get revisados() {
            return this.renglones.filter((renglon) => renglon.cantdesp >= 0);
        },
        get actual() {
            return this.pendientes.find((renglon) => renglon.item === this.elegido) ?? this.pendientes[0] ?? null;
        },
        get siguientes() {
            return this.pendientes.filter((renglon) => renglon.item !== this.actual?.item);
        },
        get unidadesSolicitadas() {
            return this.renglones.reduce((total, renglon) => total + renglon.cantidad, 0);
        },
        get unidadesDespachadas() {
            return this.revisados.reduce((total, renglon) => total + renglon.cantdesp, 0);
        },
        get unidadesFaltantes() {
            return this.pendientes.reduce((total, renglon) => total + renglon.cantidad, 0);
        },
        get ubicacionAlmacen() {
            return todas(this.actual?.ubicacion)[0] ?? null;
        },
        get detalleAlmacen() {
            return describir(this.ubicacionAlmacen, this.planoAlmacen);
        },
        /** El producto que toca después del actual. */
        get proximo() {
            return this.siguientes[0] ?? null;
        },
        get ubicacionProxima() {
            return todas(this.proximo?.ubicacion)[0] ?? null;
        },
        get detalleProximo() {
            return describir(this.ubicacionProxima, this.planoAlmacen);
        },
        /** El mapa tiene sentido si el módulo está activo y algún producto trae ubicación del almacén. */
        get conMapa() {
            return Boolean(urls.plano) && this.renglones.some((renglon) => todas(renglon.ubicacion).length > 0);
        },
        get progreso() {
            return this.renglones.length ? Math.round((this.revisados.length / this.renglones.length) * 100) : 0;
        },

        init() {
            this.iniciarLector();
            this.$watch('actual?.item', () => {
                this.mostrarEnMapa();
                this.anunciar();
            });
            this.$watch('proximo?.item', () => this.mostrarEnMapa());
            this.$el.addEventListener('alpine:destroy', () => visor?.destruir());
            this.$nextTick(() => this.mostrarEnMapa());
            this.anunciar();
        },

        /** Dice dónde está el producto en curso y cuántas unidades escanear. */
        anunciar() {
            if (this.actual) {
                this.decir(indicacion(this.actual.ubicacion, this.actual.cantidad));
            } else if (this.renglones.length) {
                this.decir('Pedido completo. Ya puedes terminar el picking.');
            }
        },

        /** Un escaneo más del producto que se está contando. */
        contarUnidad() {
            const total = this.actual.cantidad;
            if (this.cantidad >= total) {
                return this.avisar(`Ya escaneaste las ${total} unidades.`);
            }
            this.cantidad = (Number(this.cantidad) || 0) + 1;
            sonido.exito();
            this.decirConteo();
        },

        /** Dice cuántas lleva; al completar avisa que están listas y guarda. */
        decirConteo() {
            const total = this.actual.cantidad;
            if (this.cantidad >= total) {
                this.decir(`${escaneadas(this.cantidad, total)}. ${total === 1 ? 'Unidad lista' : 'Unidades listas'}.`, { interrumpir: true, repetible: false });
                this.listasDichas = true;
                this.guardar();
                return;
            }
            this.decir(escaneadas(this.cantidad, total), { interrumpir: true, repetible: false });
        },

        normalizar(codigo) {
            // El legacy ignora los ceros a la izquierda al comparar códigos de barras.
            return String(codigo ?? '').trim().replace(/^0+/, '');
        },

        leer() {
            const codigo = this.normalizar(this.lectura);
            this.lectura = '';
            if (!codigo || !this.actual) {
                return;
            }
            if (this.seleccionado) {
                if (this.conteo && !this.manual && this.normalizar(this.actual.barra) === codigo) {
                    return this.contarUnidad();
                }
                return this.avisar(
                    this.conteo && !this.manual
                        ? `Ese no es ${this.actual.desprod}. Escanea sus unidades o guarda la cantidad.`
                        : `Primero confirma la cantidad de ${this.actual.desprod}.`,
                );
            }

            const coincidencias = this.renglones.filter((renglon) => this.normalizar(renglon.barra) === codigo);
            if (coincidencias.length === 0) {
                return this.avisar(`El código ${codigo} no está en este pedido.`, 'error', 'Ese código no está en este pedido.');
            }

            const pendiente = coincidencias.find((renglon) => renglon.cantdesp < 0);
            if (!pendiente) {
                return this.avisar('Ese producto ya fue revisado.');
            }

            if (pendiente.item !== this.actual.item) {
                if (!this.ordenLibre) {
                    return this.avisar(
                        `Ese no es el siguiente producto. Busca primero ${this.actual.desprod} en ${this.actual.ubicacion}.`,
                        'error',
                        `Ese no es el siguiente producto. ${indicacion(this.actual.ubicacion, this.actual.cantidad)}`,
                    );
                }
                this.elegido = pendiente.item;
            }

            sonido.exito();
            this.empezarConfirmacion(false);
        },

        /** Con orden libre, tocar un producto de "Siguientes" lo trae como producto en curso. */
        elegir(renglon) {
            if (!this.ordenLibre || this.seleccionado) {
                return;
            }
            this.elegido = renglon.item;
            this.mensaje = '';
            window.scrollTo({ top: 0, behavior: 'smooth' });
            this.$nextTick(() => this.$refs.lectura?.focus());
        },

        seleccionar(manual) {
            if (manual && requiereClave) {
                this.clave = '';
                this.$refs.clave.showModal();
                this.$nextTick(() => this.$refs.campoClave.focus());
                return;
            }
            this.empezarConfirmacion(manual);
        },

        confirmarClave() {
            this.$refs.clave.close();
            this.empezarConfirmacion(true);
        },

        empezarConfirmacion(manual) {
            this.manual = manual;
            this.seleccionado = this.actual.item;
            // Contando unidad por unidad, el escaneo que abrió la confirmación es la primera.
            const contando = this.conteo && !manual;
            this.cantidad = contando ? 1 : this.actual.cantidad;
            this.listasDichas = false;
            this.mensaje = '';
            this.$nextTick(() => this.$refs.confirmar?.focus());
            if (contando) {
                this.decirConteo();
            }
        },

        sumar(unidades) {
            this.cantidad = Math.min(Math.max((Number(this.cantidad) || 0) + unidades, 0), this.actual.cantidad);
        },

        async guardar() {
            const renglon = this.renglones.find((r) => r.item === this.seleccionado);
            if (!renglon || this.guardando) {
                return;
            }

            const cantidad = Number(this.cantidad);
            if (!Number.isInteger(cantidad) || cantidad < 0 || cantidad > renglon.cantidad) {
                return this.avisar(`La cantidad debe estar entre 0 y ${renglon.cantidad}.`);
            }

            this.guardando = true;
            try {
                const { data } = await window.axios.post(urls.cantidad, {
                    item: renglon.item,
                    cantidad,
                    manual: this.manual,
                    clave: this.clave || null,
                });
                renglon.cantdesp = data.cantdesp;
                renglon.lotes = data.lotes ?? [];
                const lotes = renglon.lotes.length ? ` Lote ${renglon.lotes.map((l) => renglon.lotes.length > 1 ? `${l.lote} (${l.cantidad})` : l.lote).join(', ')}.` : '';
                this.avisar(`${renglon.desprod}: ${data.cantdesp} de ${renglon.cantidad}.${lotes}`, 'exito', this.listasDichas
                    ? null
                    : (data.cantdesp === renglon.cantidad
                        ? `${renglon.cantidad === 1 ? 'Unidad lista' : 'Unidades listas'}.`
                        : `Guardadas ${data.cantdesp} de ${unidades(renglon.cantidad)}.`));
                this.cancelar();
                // Guardado el elegido, la pantalla vuelve al primero pendiente de la lista.
                this.elegido = null;
            } catch (error) {
                this.avisar(error.response?.data?.mensaje ?? 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.');
            } finally {
                this.guardando = false;
                this.$nextTick(() => this.$refs.lectura?.focus());
            }
        },

        cancelar() {
            this.seleccionado = null;
            this.cantidad = 0;
            this.manual = false;
            this.clave = '';
        },

        async alternarAlerta(renglon) {
            const anterior = renglon.alertalote;
            renglon.alertalote = anterior ? 0 : 1;
            try {
                const { data } = await window.axios.post(urls.alerta, { item: renglon.item });
                renglon.alertalote = data.alertalote;
            } catch (error) {
                renglon.alertalote = anterior;
                this.avisar(error.response?.data?.mensaje ?? 'No se pudo cambiar la alerta de lote.');
            }
        },

        alternarMapa() {
            this.mapaVisible = !this.mapaVisible;
            try {
                localStorage.setItem(CLAVE_MAPA, this.mapaVisible ? 'on' : 'off');
            } catch {
                // La preferencia dura solo mientras la página esté abierta.
            }
            if (this.mapaVisible) {
                this.$nextTick(() => {
                    this.$refs.mapa?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    this.mostrarEnMapa();
                });
            }
        },

        /** Lleva el mapa al producto en curso y marca el que sigue; el visor se crea la primera vez. */
        async mostrarEnMapa() {
            if (!this.mapaVisible || !this.conMapa || this.cargandoMapa) {
                return;
            }
            this.mensajeAlmacen = '';
            this.viendoRecorrido = false;
            if (!visor) {
                this.cargandoMapa = true;
                try {
                    const { data } = await window.axios.get(urls.plano);
                    this.planoAlmacen = data;
                    visor = await crearVisor(this.$refs.visorAlmacen, data);
                } catch (error) {
                    this.mensajeAlmacen = 'No se pudo cargar el almacén. Revisa la conexión.';
                    return;
                } finally {
                    this.cargandoMapa = false;
                }
            }
            if (!this.actual) {
                visor.resaltar(null);
                return;
            }
            if (!this.ubicacionAlmacen) {
                visor.resaltar(null, [], { siguiente: this.ubicacionProxima });
                this.mensajeAlmacen = 'Este producto no tiene una ubicación del almacén registrada.';
                return;
            }
            const siguientes = this.siguientes.map((renglon) => todas(renglon.ubicacion)[0]).filter(Boolean);
            if (!visor.resaltar(this.ubicacionAlmacen, siguientes, { siguiente: this.ubicacionProxima })) {
                this.mensajeAlmacen = `La ubicación ${this.ubicacionAlmacen.codigo} no está en el plano del almacén.`;
            }
        },

        /** Alterna entre la ubicación del producto en curso y la vista de las dos, la actual y la siguiente. */
        alternarRecorrido() {
            if (this.viendoRecorrido) {
                visor?.verAhora();
                this.viendoRecorrido = false;
                return;
            }
            this.viendoRecorrido = Boolean(visor?.verRecorrido());
        },

        navegar3d(accion) {
            visor?.navegar(accion);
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
