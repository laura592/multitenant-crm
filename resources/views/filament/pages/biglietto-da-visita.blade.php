<x-filament-panels::page>
    <form wire:submit="salva">
        {{ $this->form }}

        @if ($letto)
            <div class="mt-6 flex justify-end">
                <x-filament::button type="submit" size="lg" icon="heroicon-o-check">
                    Crea la richiesta
                </x-filament::button>
            </div>
        @endif
    </form>
</x-filament-panels::page>
