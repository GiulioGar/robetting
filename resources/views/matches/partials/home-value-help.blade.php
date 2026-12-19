{{-- "Cosa significa VALUE": help trigger of the experimental mean odds comparison (once per competition). Opened by robetting-value-tip.js
     (hover on desktop, tap / Enter / Space everywhere). Optional $class for placement. Static text: no number here comes from the data. --}}
<span class="rb-vh {{ $class ?? '' }}" role="button" tabindex="0" aria-expanded="false" data-rb-tip data-rb-tip-hover data-testid="home-value-help" aria-label="Cosa significa VALUE">
    <svg viewBox="0 0 16 16" width="11" height="11" aria-hidden="true" focusable="false"><circle cx="8" cy="8" r="6.6" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M6.2 6.2a1.9 1.9 0 1 1 2.6 1.75c-.5.22-.8.6-.8 1.15v.4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="8" cy="11.6" r=".9" fill="currentColor"/></svg>@isset($text)<span class="rb-vh__lbl" aria-hidden="true">{{ $text }}</span>@endisset
    <span class="rb-tip__src" hidden>
        <span class="rb-vh__title"><img src="{{ asset('images/branding/value-mascot.svg') }}" alt="" width="18" height="18">Cosa significa VALUE</span>
        <span class="rb-vh__text">Confrontiamo la probabilità calcolata da ROBETTING con la <b>quota media dei bookmaker</b>. Quando la nostra stima è più alta di quella che la quota lascia intendere, la segnaliamo con <b>VALUE</b>: la quota <em>potrebbe</em> essere più generosa del dovuto.</span>
        <span class="rb-vh__ex" aria-label="Esempio: ROBETTING 62 per cento, quota 1.70 pari al 59 per cento, differenza più 3 punti, VALUE">
            <span class="rb-vh__ex-lbl">Esempio</span>
            <span class="rb-vh__ex-row"><span><small>ROBETTING</small><b>62%</b></span><i aria-hidden="true">vs</i><span><small>Quota 1.70</small><b>59%</b></span><i aria-hidden="true">→</i><span class="is-value"><small>+3 punti</small><b>VALUE</b></span></span>
        </span>
        <span class="rb-vh__warn"><b>Non è un consiglio di gioco.</b> È un confronto matematico: il modello può sbagliare e la quota media non è per forza disponibile presso un singolo bookmaker.</span>
    </span>
</span>
