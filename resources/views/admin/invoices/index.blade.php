@extends('layouts.admin')

@section('title', 'Invoice — Admin TSI')

@section('content')
@include('admin.partials.pm-head', [
    'title' => 'Invoice',
    'subtitle' => 'Buat tagihan, cetak PDF, dan catat pembayaran.',
    'actions' => '<a href="' . route('admin.invoices.settings') . '" class="btn-secondary !min-h-11 !px-4 text-sm">Pengaturan invoice</a>'
        . '<a href="' . route('admin.invoices.create') . '" class="btn-primary !min-h-11 !px-5 text-sm">+ Invoice baru</a>',
])

@if ($pairCount > 0)
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 border border-amber-300 bg-amber-50 px-5 py-3.5 text-sm text-dark-300">
        <p>Ada <strong>{{ $pairCount }} pasangan invoice DP + pelunasan</strong> yang belum tersambung, sehingga tagihannya terhitung dua kali.</p>
        <a href="{{ route('admin.invoices.pairs') }}" class="font-semibold underline">Periksa &amp; sambungkan</a>
    </div>
@endif

<dl class="mb-6 grid gap-1.5 sm:grid-cols-3">
    <div class="border border-line bg-white px-5 py-4">
        <dt class="text-sm text-dark-100">Total tagihan</dt>
        <dd class="num font-display text-2xl font-extrabold text-dark-300">@rp($totals['total'])</dd>
    </div>
    <div class="border border-line bg-white px-5 py-4">
        <dt class="text-sm text-dark-100">Sudah dibayar</dt>
        <dd class="num font-display text-2xl font-extrabold text-emerald-700">@rp($totals['paid'])</dd>
    </div>
    <div class="bg-dark-300 px-5 py-4 text-white">
        <dt class="text-sm text-white/75">Belum dibayar</dt>
        <dd class="num font-display text-2xl font-extrabold">@rp($totals['unpaid']['total'])</dd>
        <dd class="mt-1 text-xs text-white/75">{{ $totals['unpaid']['count'] }} invoice tanpa pembayaran · DP tidak dihitung</dd>
    </div>
</dl>

<form method="GET" class="mb-5 flex flex-wrap gap-2" role="search">
    <select name="status" class="field !w-auto !py-2 text-sm" aria-label="Status">
        <option value="">Semua status</option>
        <option value="unpaid" @selected(($filters['status'] ?? '') === 'unpaid')>Belum Bayar</option>
        <option value="partial" @selected(($filters['status'] ?? '') === 'partial')>DP</option>
        <option value="paid" @selected(($filters['status'] ?? '') === 'paid')>Lunas</option>
    </select>
    <select name="group" class="field !w-auto !py-2 text-sm" aria-label="Kelompokkan">
        <option value="">Tanpa kelompok</option>
        @foreach (\App\Models\Invoice::GROUPINGS as $value => $label)
            <option value="{{ $value }}" @selected($groupBy === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Cari nomor / klien" class="field !w-full !py-2 text-sm sm:!w-64" aria-label="Cari invoice">
    <button type="submit" class="btn-ink !min-h-10 !px-4 text-sm">Terapkan</button>
</form>

@if ($groupBy)
    <div class="space-y-6 md:hidden">
        @forelse ($invoices as $group)
            <section aria-labelledby="m-group-{{ $group->group_key }}">
                <h2 id="m-group-{{ $group->group_key }}" class="font-bold text-dark-300 [overflow-wrap:anywhere]">{{ $group->label }}</h2>
                <p class="num mb-2 text-sm text-dark-100">@include('admin.invoices.partials.group-summary')</p>
                <ul class="space-y-2">
                    @foreach ($group->invoices as $invoice)
                        @include('admin.invoices.partials.card')
                    @endforeach
                </ul>
            </section>
        @empty
            <p class="border border-line bg-white px-4 py-10 text-center text-dark-100">Belum ada invoice.</p>
        @endforelse
    </div>
@else
    <ul class="space-y-2 md:hidden">
        @forelse ($invoices as $invoice)
            @include('admin.invoices.partials.card')
        @empty
            <li class="border border-line bg-white px-4 py-10 text-center text-dark-100">Belum ada invoice.</li>
        @endforelse
    </ul>
@endif
<div class="hidden overflow-x-auto border border-line bg-white md:block">
    <table class="w-full text-sm">
        <thead class="border-b border-line bg-dark-50 text-left text-dark-300">
            <tr>
                <th class="px-4 py-3 font-semibold">Nomor</th>
                @unless ($groupBy === 'client')<th class="px-4 py-3 font-semibold">Klien</th>@endunless
                <th class="px-4 py-3 font-semibold">Tanggal</th>
                <th class="px-4 py-3 text-right font-semibold">Total</th>
                <th class="px-4 py-3 text-right font-semibold">Dibayar</th>
                <th class="px-4 py-3 font-semibold">Status</th>
                <th class="px-4 py-3"><span class="sr-only">Aksi</span></th>
            </tr>
        </thead>
        @if ($groupBy && $invoices->isNotEmpty())
            @foreach ($invoices as $group)
                <tbody class="divide-y divide-line border-b border-line last:border-b-0">
                    <tr class="bg-dark-50">
                        <th scope="rowgroup" colspan="{{ $groupBy === 'client' ? 6 : 7 }}" class="px-4 py-3 text-left font-normal">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                                <span class="font-bold text-dark-300">{{ $group->label }}</span>
                                <span class="num text-dark-100">@include('admin.invoices.partials.group-summary')</span>
                            </div>
                        </th>
                    </tr>
                    @foreach ($group->invoices as $invoice)
                        @include('admin.invoices.partials.row')
                    @endforeach
                </tbody>
            @endforeach
        @else
            <tbody class="divide-y divide-line">
                @forelse ($invoices as $invoice)
                    @include('admin.invoices.partials.row')
                @empty
                    <tr><td colspan="7" class="px-4 py-10 text-center text-dark-100">Belum ada invoice.</td></tr>
                @endforelse
            </tbody>
        @endif
    </table>
</div>
<div class="mt-6">{{ $invoices->links() }}</div>
@endsection
