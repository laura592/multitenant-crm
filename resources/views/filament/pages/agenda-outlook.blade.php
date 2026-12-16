{{-- Classi scritte per esteso: app.css scansiona i .blade.php ma non app/**,
     e la tavolozza e' quella standard (niente bg-info-*, bg-warning-*, che
     nel CSS precompilato di Filament non esistono). --}}
<div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
    <p>
        Copia questo indirizzo, poi in Outlook:
        <strong>Calendario &rarr; Aggiungi calendario &rarr; Iscriviti da Internet</strong>,
        incollalo e dagli un nome.
    </p>

    <div
        x-data="{ copiato: false }"
        class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800"
    >
        <code
            x-ref="link"
            class="block break-all text-xs text-gray-800 dark:text-gray-200"
        >{{ $link }}</code>

        <button
            type="button"
            class="mt-2 inline-flex items-center gap-1 rounded-md bg-gray-900 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-gray-700 dark:bg-gray-100 dark:text-gray-900 dark:hover:bg-white"
            x-on:click="
                navigator.clipboard.writeText($refs.link.textContent.trim());
                copiato = true;
                setTimeout(() => copiato = false, 2000);
            "
        >
            <span x-show="! copiato">Copia il link</span>
            <span x-show="copiato" x-cloak>Copiato</span>
        </button>
    </div>

    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 dark:border-amber-700 dark:bg-amber-950">
        <p class="font-medium text-amber-900 dark:text-amber-200">Due cose da sapere</p>
        <ul class="mt-1 list-disc space-y-1 pl-5 text-amber-900 dark:text-amber-200">
            <li>
                <strong>Si legge e basta.</strong> Quello che sposti in Outlook
                il CRM non lo sa: per cambiare un appuntamento si passa da qui.
            </li>
            <li>
                <strong>Il link vale come una password.</strong> Chi ce l'ha
                vede la tua agenda senza fare login. Se finisce dove non deve,
                rigeneralo qui sotto: il vecchio smette di funzionare subito.
            </li>
        </ul>
    </div>

    <p class="text-xs text-gray-500 dark:text-gray-400">
        Outlook ricontrolla i calendari da Internet ogni qualche ora, non
        all'istante: una cosa inserita adesso puo' metterci un po' a comparire.
        Il calendario copre due mesi indietro e un anno avanti.
    </p>
</div>
