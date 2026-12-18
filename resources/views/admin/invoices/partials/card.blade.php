{{-- One invoice in the mobile list. Expects $invoice, $groupBy. --}}
@php
    $badge = ['paid' => 'bg-emerald-50 text-emerald-800', 'partial' => 'bg-amber-50 text-amber-900', 'unpaid' => 'bg-red-50 text-red-800'];
@endphp
<li class="border border-line bg-white p-4" x-data="{ pay: false }">
    <div class="flex items-start justify-between gap-3">
        <a href="{{ route('admin.invoices.edit', $invoice) }}" class="num min-w-0 font-semibold text-dark-300 [overflow-wrap:anywhere] hover:underline">{{ $invoice->invoice_number }}</a>
        <span class="shrink-0 px-2 py-0.5 text-xs font-bold {{ $badge[$invoice->document_status] }}">{{ $invoice->status_label }}</span>@if ($invoice->settledBy)<span class="mt-0.5 block text-xs text-dark-100">dilunasi di {{ $invoice->settledBy->invoice_number }}</span>@elseif ($invoice->settles)<span class="mt-0.5 block text-xs text-dark-100">pelunasan {{ $invoice->settles->invoice_number }}</span>@endif
    </div>
    <p class="text-sm text-dark-100">@unless ($groupBy === 'client'){{ $invoice->client_name }} · @endunless{{ $invoice->invoice_date->translatedFormat('d M Y') }}</p>
    <dl class="num mt-3 grid grid-cols-2 gap-2 text-sm">
        <div><dt class="text-xs text-dark-100">Total</dt><dd class="font-semibold text-dark-300">@rp($invoice->document_total)</dd></div>
        <div><dt class="text-xs text-dark-100">Dibayar</dt><dd class="text-dark-200">@rp($invoice->paid_amount)</dd></div>
    </dl>
    <form method="POST" action="{{ route('admin.invoices.payments.store', $invoice) }}" x-show="pay" x-cloak class="mt-3 flex gap-2">
        @csrf
        <input type="hidden" name="paid_at" value="{{ today()->format('Y-m-d') }}">
        <label class="sr-only" for="m-paid-{{ $invoice->id }}">Jumlah pembayaran baru (hari ini)</label>
        <input id="m-paid-{{ $invoice->id }}" type="number" name="amount" min="1" max="{{ $invoice->remaining }}" step="any" value="{{ (float) $invoice->remaining }}" class="field num !py-2">
        <button type="submit" class="btn-ink !min-h-0 !px-4 text-sm">Simpan</button>
    </form>
    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 border-t border-line pt-3 text-sm">
        <a href="{{ route('admin.invoices.pdf', $invoice) }}" target="_blank" rel="noopener" class="font-semibold text-dark-300 underline">PDF</a>
        @if ($invoice->status !== 'paid')
            <button type="button" @click="pay = !pay" class="font-semibold text-emerald-700 underline">Catat bayar</button>
        @endif
        <a href="{{ route('admin.invoices.edit', $invoice) }}" class="font-semibold text-primary-700 underline">Ubah</a>
    </div>
</li>
