<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header url="https://www.alexcaffe.com">
            {{ config('app.name') }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            {{-- Vuoto come nella versione HTML: i dati dell'azienda stanno
                 nel corpo, il nome del gestionale non si manda ai clienti. --}}
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
