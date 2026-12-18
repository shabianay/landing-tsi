{{-- One invoice in the desktop table. Expects $invoice, $groupBy. --}}
@php
    $badge = ['paid' => 'bg-emerald-50 text-emerald-800', 'partial' => 'bg-amber-50 text-amber-900', 'unpaid' => 'bg-red-50 text-red-800'];
@endphp
<tr class="align-top hover:bg-dark-50/60" x-data="{ pay: false }">
    <td class="num px-4 py-3 font-semibold text-dark-300">{{ $invoice->invoice_number }}</td>
    @unless ($groupBy === 'client')<td class="px-4 py-3 text-dark-200">{{ $invoice->client_name }}</td>@endunless
    <td class="px-4 py-3 text-dark-100">{{ $invoice->invoice_date->translatedFormat('d M Y') }}</td>
    <td class="num px-4 py-3 text-right font-semibold text-dark-300">@rp($invoice->document_total)</td>
    <td class="num px-4 py-3 text-right text-dark-200">
        @rp($invoice->paid_amount)
        <form method="POST" action="{{ route('admin.invoices.payments.store', $invoice) }}" x-show="pay" x-cloak class="mt-2 flex justify-end gap-1">
            @csrf
            <input type="hidden" name="paid_at" value="{{ today()->format('Y-m-d') }}">
            <label class="sr-only" for="paid-{{ $invoice->id }}">Jumlah pembayaran baru (hari ini)</label>
            <input id="paid-{{ $invoice->id }}" type="number" name="amount" min="1" max="{{ $invoice->remaining }}" step="any" value="{{ (float) $invoice->remaining }}" class="w-32 border-line py-1 text-right text-sm">
            <button type="submit" class="bg-dark-300 px-2.5 text-xs font-semibold text-white">Simpan</button>
        </form>
    </td>
    <td class="px-4 py-3"><span class="px-2 py-0.5 text-xs font-bold {{ $badge[$invoice->document_status] }}">{{ $invoice->status_label }}</span>@if ($invoice->settledBy)<span class="mt-0.5 block text-xs text-dark-100">dilunasi di {{ $invoice->settledBy->invoice_number }}</span>@elseif ($invoice->settles)<span class="mt-0.5 block text-xs text-dark-100">pelunasan {{ $invoice->settles->invoice_number }}</span>@endif</td>
    <td class="px-4 py-3">
        <div class="flex flex-wrap justify-end gap-x-3 gap-y-1">
            <a href="{{ route('admin.invoices.pdf', $invoice) }}" target="_blank" rel="noopener" class="font-semibold text-dark-300 hover:underline">PDF</a>
            @if ($invoice->status !== 'paid')
                <button type="button" @click="pay = !pay" class="font-semibold text-emerald-700 hover:underline" :aria-expanded="pay.toString()">Catat bayar</button>
            @endif
            <a href="{{ route('admin.invoices.edit', $invoice) }}" class="font-semibold text-primary-700 hover:underline">Ubah</a>
            @unless ($invoice->settledBy)
                <form method="POST" action="{{ route('admin.invoices.destroy', $invoice) }}" data-confirm="Hapus invoice {{ $invoice->invoice_number }}?">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="font-semibold text-red-700 hover:underline">Hapus</button>
                </form>
            @endunless
        </div>
    </td>
</tr>
