{{-- Guía por voz del picking (sides_cfg.pickingVoz). El x-data que lo contiene debe incluir guiaVoz() (resources/js/voz.js). --}}
<div x-show="guiaVoz" x-cloak {{ $attributes->merge(['class' => 'flex flex-wrap gap-2']) }}>
    <button type="button" @click="alternarVoz()" :aria-pressed="conVoz.toString()"
            :class="conVoz ? 'bg-primary text-on-primary ring-primary' : 'bg-white text-slate-600 ring-slate-300 hover:bg-slate-50'"
            class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-bold ring-1">
        <svg class="size-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! \App\Support\IconosSvg::path('voz') !!}</svg>
        <span x-text="conVoz ? 'Guía por voz' : 'Voz apagada'"></span>
    </button>
    <button type="button" x-show="conVoz" @click="repetirVoz()"
            class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-xs font-bold text-slate-600 ring-1 ring-slate-300 hover:bg-slate-50">
        <svg class="size-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! \App\Support\IconosSvg::path('repetir') !!}</svg>
        Repetir
    </button>
</div>
