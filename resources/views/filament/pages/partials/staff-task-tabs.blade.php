@php($counts = $this->tabCounts())
<x-filament::tabs>
    @foreach (\App\Filament\Pages\MyTasksPage::TABS as $key => $label)
        <x-filament::tabs.item :active="$this->show === $key" wire:click="pickTab('{{ $key }}')" :badge="\App\Models\Order::banglaDigits($counts[$key])">
            {{ $label }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
