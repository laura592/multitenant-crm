<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header url="https://www.alexcaffe.com">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
{{-- Il "© Alex Partner Hub. All rights reserved." di Laravel e' sparito
     (Laura, 23/12/2026): era in inglese e portava in fondo a ogni mail il
     nome interno del gestionale, che il cliente non conosce. I dati
     dell'azienda li mette gia' il blocco footer-tenant. --}}
@isset($footer)
{!! $footer !!}
@endisset
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
