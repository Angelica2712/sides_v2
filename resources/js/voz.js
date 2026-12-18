/**
 * Guía por voz del picking (sides_cfg.pickingVoz): dice la ubicación del renglón, cuántas
 * unidades escanear, cuenta cada unidad y avisa cuando están listas. Usa la voz del navegador
 * (Web Speech API, speechSynthesis): sin servidor ni costo, y funciona sin internet si el equipo
 * tiene una voz en español instalada.
 *
 * Los navegadores no dejan hablar a una página hasta que el usuario la toca o presiona una tecla
 * (el escáner cuenta como teclado): lo que se pida decir antes queda guardado y se dice con ese
 * primer gesto. Cada despachador puede silenciarla en su equipo (localStorage).
 */
import { formatoActual, interpretar, ZONAS } from './ubicacion';

const CLAVE_VOZ = 'sidesVozPicking';

/** Nombre de cada letra en español, para que «B» no se lea como una palabra. */
const LETRAS = {
    A: 'a', B: 'be', C: 'ce', D: 'de', E: 'e', F: 'efe', G: 'ge', H: 'hache', I: 'i', J: 'jota', K: 'ka',
    L: 'ele', M: 'eme', N: 'ene', Ñ: 'eñe', O: 'o', P: 'pe', Q: 'cu', R: 'erre', S: 'ese', T: 'te', U: 'u',
    V: 'uve', W: 'doble uve', X: 'equis', Y: 'ye', Z: 'zeta',
};

const sintesis = typeof window !== 'undefined' ? window.speechSynthesis : undefined;
const CLAVE_NOMBRE = 'sidesVozNombre';
let vozEspanol = null;
let vocesListas = false;
let esperandoVoz = [];
let ultimo = '';
let pendiente = null;

function preferencia() {
    try {
        return localStorage.getItem(CLAVE_VOZ) !== 'off';
    } catch {
        return true;
    }
}

/**
 * Una sola voz para todo el picking: se elige una vez y no cambia más (ni cuando el navegador
 * termina de cargar otras voces, ni de una página a otra: el equipo la recuerda en localStorage).
 * Solo voces instaladas en el equipo: las de internet (p. ej. «Google español» de Chrome) fallan
 * con frases sueltas y el navegador dice esas con otra voz.
 */
function elegirVoz() {
    if (vocesListas) {
        return;
    }
    const voces = sintesis?.getVoices() ?? [];
    if (!voces.length) {
        return;
    }
    const espanol = voces.filter((v) => v.lang?.toLowerCase().startsWith('es'));
    const locales = espanol.filter((v) => v.localService);
    const candidatas = locales.length ? locales : espanol;
    let guardada = null;
    try {
        guardada = localStorage.getItem(CLAVE_NOMBRE);
    } catch {
        // Sin localStorage se elige igual, solo que por página.
    }
    const orden = ['es-ve', 'es-419', 'es-us', 'es-mx', 'es-co', 'es-es'];
    vozEspanol = candidatas.find((v) => v.name === guardada)
        ?? orden.map((lang) => candidatas.find((v) => v.lang.toLowerCase().replace('_', '-') === lang)).find(Boolean)
        ?? candidatas[0]
        ?? null;
    try {
        if (vozEspanol) localStorage.setItem(CLAVE_NOMBRE, vozEspanol.name);
    } catch {
        // Igual que arriba.
    }
    vozLista();
}

/** Ya hay voz (o el equipo no trae ninguna): se dice lo que esperaba. */
function vozLista() {
    if (vocesListas) return;
    vocesListas = true;
    const cola = esperandoVoz;
    esperandoVoz = [];
    cola.forEach(([texto, interrumpir]) => hablar(texto, interrumpir));
}

if (sintesis) {
    elegirVoz();
    sintesis.addEventListener?.('voiceschanged', elegirVoz);
    // Hay navegadores que nunca avisan: pasado un momento se habla con la voz por defecto en español.
    setTimeout(() => {
        elegirVoz();
        vozLista();
    }, 1500);
}

function puedeHablarYa() {
    // Sin la API de activación (Safari viejo) se intenta y, si el navegador lo rechaza, queda pendiente.
    return navigator.userActivation ? navigator.userActivation.hasBeenActive : true;
}

function esperarGesto() {
    const alPrimerGesto = () => {
        document.removeEventListener('pointerdown', alPrimerGesto, true);
        document.removeEventListener('keydown', alPrimerGesto, true);
        if (pendiente) {
            const texto = pendiente;
            pendiente = null;
            hablar(texto, true);
        }
    };
    document.addEventListener('pointerdown', alPrimerGesto, true);
    document.addEventListener('keydown', alPrimerGesto, true);
}

function hablar(texto, interrumpir) {
    if (!puedeHablarYa()) {
        pendiente = pendiente && !interrumpir ? `${pendiente} ${texto}` : texto;
        esperarGesto();
        return;
    }
    if (!vocesListas) {
        // Sin esperar, la primera frase saldría con la voz por defecto y las demás con la elegida.
        esperandoVoz = interrumpir ? [[texto, true]] : [...esperandoVoz, [texto, false]];
        return;
    }
    if (interrumpir) {
        sintesis.cancel();
    }
    const frase = new SpeechSynthesisUtterance(texto);
    frase.lang = vozEspanol?.lang ?? 'es-ES';
    if (vozEspanol) {
        frase.voice = vozEspanol;
    }
    frase.rate = 1.05;
    frase.pitch = 1;
    frase.onerror = (evento) => {
        if (evento.error === 'not-allowed') {
            pendiente = texto;
            esperarGesto();
        }
    };
    // Chrome a veces queda en pausa si la pestaña estuvo oculta.
    sintesis.resume();
    sintesis.speak(frase);
}

export const voz = {
    disponible: Boolean(sintesis),
    activa: preferencia(),

    /**
     * Dice el texto. interrumpir corta lo que se esté diciendo (el conteo de unidades no espera
     * a la frase anterior); repetible = lo que repite el botón «Repetir».
     */
    decir(texto, { interrumpir = false, repetible = true } = {}) {
        if (!texto) return;
        if (repetible) {
            ultimo = texto;
        }
        if (this.disponible && this.activa) {
            hablar(texto, interrumpir);
        }
    },

    repetir() {
        if (ultimo && this.disponible) {
            hablar(ultimo, true);
        }
    },

    alternar() {
        this.activa = !this.activa;
        try {
            localStorage.setItem(CLAVE_VOZ, this.activa ? 'on' : 'off');
        } catch {
            // La preferencia dura solo mientras la página esté abierta.
        }
        if (this.disponible) {
            sintesis.cancel();
            pendiente = null;
            if (this.activa) {
                hablar('Guía por voz activada.', true);
                if (ultimo) hablar(ultimo, false);
            }
        }
        return this.activa;
    },
};

/** «A01PICKPAE05A» → «a, 1, pe i ce ka pe a e, 5, a»: letras por su nombre y números enteros. */
export function deletrear(codigo) {
    return (String(codigo).toUpperCase().match(/[A-ZÑ]+|\d+/g) ?? [])
        .map((trozo) => (/^\d+$/.test(trozo) ? String(Number(trozo)) : [...trozo].map((l) => LETRAS[l] ?? l).join(' ')))
        .join(', ');
}

/**
 * Cómo se dice una ubicación. En el formato de la droguería sale parte por parte con sus nombres
 * («pasillo 3, anaquel 12, estante be, posición 4»); la zona solo si no es la de picking. Una
 * ubicación del ERP fuera de formato («A01/Existencias/Picking/Area A/A01PICKPAE05A») se deletrea
 * por su último tramo. Con varias (separadas con «;») vale la primera, la de picking.
 */
export function ubicacionHablada(texto) {
    const primera = String(texto ?? '').split(';')[0].trim();
    if (!primera) {
        return 'Sin ubicación registrada';
    }
    const formato = formatoActual();
    const ubicacion = interpretar(primera, formato);
    if (!ubicacion) {
        return `Ubicación ${deletrear(primera.split('/').pop())}`;
    }

    return formato.partes
        .filter((parte) => ubicacion.textos[parte.rol] !== undefined)
        .map((parte) => {
            const escrito = ubicacion.textos[parte.rol];
            if (parte.rol === 'zona') {
                return escrito === 'PK' ? null : `zona ${ZONAS[escrito] ?? deletrear(escrito)}`;
            }
            const valor = /^\d+$/.test(escrito) ? String(Number(escrito)) : deletrear(escrito);
            return `${parte.nombre.toLowerCase()} ${valor}`;
        })
        .filter(Boolean)
        .join(', ');
}

export function unidades(cantidad) {
    return cantidad === 1 ? 'una unidad' : `${cantidad} unidades`;
}

/** Lo que dice la voz al llegar a un renglón: dónde está y cuántas escanear. */
export function indicacion(ubicacion, cantidad) {
    const texto = ubicacionHablada(ubicacion);
    return `${texto.charAt(0).toUpperCase()}${texto.slice(1)}. Escanea ${unidades(cantidad)}.`;
}

/** Mezcla para los componentes Alpine de picking: estado del botón de voz y repetir. */
export function guiaVoz(habilitada) {
    return {
        guiaVoz: Boolean(habilitada) && voz.disponible,
        conVoz: voz.activa,

        decir(texto, opciones) {
            if (this.guiaVoz) voz.decir(texto, opciones);
        },

        alternarVoz() {
            this.conVoz = voz.alternar();
            this.$refs.lectura?.focus();
        },

        repetirVoz() {
            voz.repetir();
            this.$refs.lectura?.focus();
        },
    };
}

/** Lo que dice la voz en cada escaneo: «Una escaneada de 3», «2 escaneadas de 3». */
export function escaneadas(cantidad, total) {
    return cantidad === 1 ? `Una escaneada de ${total}` : `${cantidad} escaneadas de ${total}`;
}
