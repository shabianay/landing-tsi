<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderClient;
use App\Models\User;
use App\Support\InvoiceSettlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** DP invoice + pelunasan invoice (the studio's way of billing a deal). */
class InvoiceSettlementTest extends TestCase
{
    use RefreshDatabase;

    private OrderClient $client;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->client = OrderClient::create(['name' => 'Resha', 'address' => 'Jombang']);
    }

    /** An invoice for a deal of $price with $paid already received. */
    private function invoice(float $price, float $paid, ?string $date = null, array $extra = []): Invoice
    {
        $invoice = Invoice::create($extra + [
            'invoice_number' => 'TSI/01/2026/' . str_pad((string) ++$this->seq, 3, '0', STR_PAD_LEFT),
            'invoice_date' => $date ?? today()->subMonth()->toDateString(),
            'order_client_id' => $this->client->id, 'client_name' => 'Resha',
        ]);
        $invoice->items()->create(['item_name' => 'Website', 'item_qty' => 1, 'item_price' => $price]);
        if ($paid > 0) {
            $invoice->payments()->create(['amount' => $paid, 'paid_at' => $invoice->invoice_date]);
        }
        $invoice->syncPaidAmount();

        return $invoice->fresh();
    }

    public function test_pelunasan_invoice_bills_the_rest_and_the_deal_is_counted_once(): void
    {
        $dp = $this->invoice(2000000, 1000000);
        $this->assertSame('partial', $dp->status);

        $this->post(route('admin.invoices.settlement.store', $dp), ['invoice_date' => today()->toDateString(), 'paid_now' => 1000000, 'method' => 'BCA'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $settlement = Invoice::where('settles_invoice_id', $dp->id)->with('items')->firstOrFail();
        $this->assertNotSame($dp->invoice_number, $settlement->invoice_number);
        $this->assertEquals(2000000, $settlement->document_total);
        $this->assertEquals(1000000, (float) $settlement->credit_amount);
        $this->assertEquals(1000000, $settlement->amount_due);
        $this->assertSame('paid', $settlement->status);

        $dp = $dp->fresh('items');
        $this->assertTrue($dp->is_settled);
        $this->assertSame('DP', $dp->status_label, 'the DP invoice keeps reading DP');
        $this->assertSame('partial', $dp->document_status, 'the DP document itself still reads DP');

        $this->assertSame(['total' => 2000000.0, 'paid' => 2000000.0, 'unpaid' => ['total' => 0.0, 'count' => 0]], Invoice::summarize(Invoice::query()));

        foreach ([$dp, $settlement] as $invoice) {
            $pdf = $this->get(route('admin.invoices.pdf', $invoice));
            $pdf->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }
        $this->get(route('admin.invoices.edit', $settlement))->assertOk()->assertSee('invoice pelunasan');
        $this->get(route('admin.invoices.edit', $dp))->assertOk()->assertSee('dilunasi');
        $this->get(route('admin.invoices.index'))->assertOk()->assertSee('dilunasi di ' . $settlement->invoice_number)->assertSee('pelunasan ' . $dp->invoice_number);
    }

    public function test_pelunasan_can_be_issued_before_the_client_pays(): void
    {
        $dp = $this->invoice(2000000, 1000000);
        $this->post(route('admin.invoices.settlement.store', $dp), ['invoice_date' => today()->toDateString(), 'paid_now' => 0]);
        $settlement = Invoice::where('settles_invoice_id', $dp->id)->firstOrFail();

        $this->assertSame('unpaid', $settlement->fresh('items')->status);
        $this->assertSame(['total' => 2000000.0, 'paid' => 1000000.0, 'unpaid' => ['total' => 1000000.0, 'count' => 1]], Invoice::summarize(Invoice::query()));

        $this->post(route('admin.invoices.payments.store', $settlement), ['amount' => 1500000, 'paid_at' => today()->toDateString()])->assertSessionHasErrors('amount');
        $this->post(route('admin.invoices.payments.store', $settlement), ['amount' => 1000000, 'paid_at' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame('paid', $settlement->fresh('items')->status);
    }

    public function test_only_open_dp_invoices_can_be_settled_once(): void
    {
        $unpaid = $this->invoice(1000000, 0);
        $paid = $this->invoice(1000000, 1000000);
        $dp = $this->invoice(1000000, 400000);

        $this->post(route('admin.invoices.settlement.store', $unpaid), ['invoice_date' => today()->toDateString()])->assertSessionHasErrors('settlement');
        $this->post(route('admin.invoices.settlement.store', $paid), ['invoice_date' => today()->toDateString()])->assertSessionHasErrors('settlement');
        $this->post(route('admin.invoices.settlement.store', $dp), ['invoice_date' => today()->toDateString(), 'paid_now' => 700000])->assertSessionHasErrors('paid_now');
        $this->post(route('admin.invoices.settlement.store', $dp), ['invoice_date' => today()->toDateString(), 'paid_now' => 600000])->assertSessionHasNoErrors();
        $this->post(route('admin.invoices.settlement.store', $dp), ['invoice_date' => today()->toDateString()])->assertSessionHasErrors('settlement');
        $this->assertSame(1, Invoice::whereNotNull('settles_invoice_id')->count());
    }

    public function test_settled_dp_is_locked_and_deleting_the_pelunasan_reopens_it(): void
    {
        $dp = $this->invoice(2000000, 1000000);
        $settlement = InvoiceSettlement::create($dp, today(), 1000000);

        $this->post(route('admin.invoices.payments.store', $dp), ['amount' => 1, 'paid_at' => today()->toDateString()])->assertSessionHasErrors('amount');
        $this->delete(route('admin.invoices.payments.destroy', [$dp, $dp->payments()->first()]))->assertSessionHasErrors('amount');
        $this->assertSame(1, $dp->payments()->count());

        $this->delete(route('admin.invoices.destroy', $settlement))->assertRedirect();
        $dp = $dp->fresh('items');
        $this->assertFalse($dp->is_settled);
        $this->assertSame('partial', $dp->status);
    }

    public function test_project_is_completed_when_the_pelunasan_is_paid(): void
    {
        $order = Order::create(['order_client_id' => $this->client->id, 'client_name' => 'Resha', 'task_type' => 'Website', 'deadline' => today(), 'price' => 2000000, 'status' => 'Pending', 'payment_method' => 'QRIS']);
        $dp = $this->invoice(2000000, 0, null, ['order_id' => $order->id]);
        $this->post(route('admin.invoices.payments.store', $dp), ['amount' => 1000000, 'paid_at' => today()->subDays(5)->toDateString()]);
        $this->assertSame('Ongoing', $order->fresh()->status);

        $settlement = InvoiceSettlement::create($dp->fresh(), today(), 1000000);
        $this->assertSame($order->id, $settlement->order_id);
        $this->assertSame('Completed', $order->fresh()->status);
        $this->assertSame(today()->toDateString(), $order->fresh()->payment_lunas_date->toDateString());
    }

    public function test_unlinking_an_old_pair_restores_the_original_data(): void
    {
        $dp = $this->invoice(1000000, 500000, '2025-08-08');
        $later = $this->invoice(1000000, 1000000, '2025-08-20');
        $originalNote = $later->payments()->first()->note;
        $before = Invoice::summarize(Invoice::query());

        $this->post(route('admin.invoices.pairs.link'), ['pairs' => ["{$dp->id}-{$later->id}"]]);
        $this->assertEquals(500000, (float) $later->fresh()->paid_amount);

        $this->get(route('admin.invoices.edit', $later))->assertSee('Lepas sambungan');
        $this->post(route('admin.invoices.settlement.unlink', $later))->assertSessionHasNoErrors();

        $later = $later->fresh(['items', 'payments']);
        $this->assertNull($later->settles_invoice_id);
        $this->assertEquals(0, (float) $later->credit_amount);
        $this->assertEquals(1000000, (float) $later->paid_amount);
        $this->assertCount(1, $later->payments);
        $this->assertEquals(1000000, (float) $later->payments->first()->amount);
        $this->assertSame($originalNote, $later->payments->first()->note);
        $this->assertFalse($dp->fresh()->is_settled);
        $this->assertSame($before, Invoice::summarize(Invoice::query()));
        // The pair the admin undid is not proposed again.
        $this->assertCount(0, InvoiceSettlement::candidatePairs());
    }

    public function test_revert_migration_only_touches_pairs_linked_from_the_pairs_page(): void
    {
        $dp = $this->invoice(1000000, 500000, '2025-08-08');
        $later = $this->invoice(1000000, 1000000, '2025-08-20');
        $this->post(route('admin.invoices.pairs.link'), ['pairs' => ["{$dp->id}-{$later->id}"]]);

        $dp2 = $this->invoice(2000000, 1000000, '2026-10-01');
        $made = InvoiceSettlement::create($dp2, today(), 1000000);

        (require database_path('migrations/2026_11_28_180000_unlink_old_dp_pairs.php'))->up();

        $this->assertNull($later->fresh()->settles_invoice_id);
        $this->assertEquals(1000000, (float) $later->fresh()->paid_amount);
        $this->assertSame($dp2->id, $made->fresh()->settles_invoice_id, 'button-made pelunasan stays');
        $this->post(route('admin.invoices.settlement.unlink', $made))->assertSessionHasErrors('settlement');
    }

    public function test_list_shows_full_total_dp_stays_dp_and_pelunasan_is_lunas(): void
    {
        // The owner's example: deal 1.000.000, DP 500.000 on 001, the rest on 002.
        $dp = $this->invoice(1000000, 500000, '2026-10-10');
        $later = $this->invoice(1000000, 1000000, '2026-10-21');
        InvoiceSettlement::link($dp, $later);

        $dp = $dp->fresh('items');
        $later = $later->fresh('items');
        $this->assertSame(['DP', 1000000.0, 500000.0], [$dp->status_label, $dp->document_total, (float) $dp->paid_amount]);
        $this->assertSame(['Lunas', 1000000.0, 500000.0], [$later->status_label, $later->document_total, (float) $later->paid_amount]);

        // Filters follow the badges; totals still count the deal once.
        $this->assertSame([$dp->id], Invoice::query()->paymentStatus('partial')->pluck('id')->all());
        $this->assertSame([$later->id], Invoice::query()->paymentStatus('paid')->pluck('id')->all());
        $this->assertSame(1000000.0, Invoice::summarize(Invoice::query())['total']);

        $this->get(route('admin.invoices.index'))->assertOk()
            ->assertSee('dilunasi di ' . $later->invoice_number)
            ->assertSee('pelunasan ' . $dp->invoice_number)
            ->assertDontSee('Dilunasi');
    }

    public function test_relink_migration_links_the_pairs_that_were_undone(): void
    {
        $dp = $this->invoice(1000000, 500000, '2026-10-10');
        $later = $this->invoice(1000000, 1000000, '2026-10-21');
        $this->post(route('admin.invoices.pairs.link'), ['pairs' => ["{$dp->id}-{$later->id}"]]);
        (require database_path('migrations/2026_11_28_180000_unlink_old_dp_pairs.php'))->up();
        $this->assertNull($later->fresh()->settles_invoice_id);

        (require database_path('migrations/2026_11_28_200000_relink_old_dp_pairs.php'))->up();

        $later = $later->fresh('items');
        $this->assertSame($dp->id, $later->settles_invoice_id);
        $this->assertEquals(500000, (float) $later->paid_amount);
        $this->assertSame('Lunas', $later->status_label);
        $this->assertSame('DP', $dp->fresh('items')->status_label);
        $this->assertTrue(InvoiceSettlement::linkedFromOldPair($later), '"Lepas sambungan" stays available');
    }

    public function test_settled_dp_cannot_be_deleted_while_its_pelunasan_exists(): void
    {
        $dp = $this->invoice(2000000, 1000000);
        InvoiceSettlement::create($dp, today(), 1000000);

        $this->delete(route('admin.invoices.destroy', $dp))->assertSessionHasErrors('invoice');
        $this->assertNotNull(Invoice::find($dp->id));
        $this->assertSame(2000000.0, Invoice::summarize(Invoice::query())['total']);
    }

    public function test_settled_dp_keeps_its_amounts_but_date_and_notes_can_change(): void
    {
        $dp = $this->invoice(2000000, 1000000);
        InvoiceSettlement::create($dp, today(), 1000000);
        $form = ['invoice_date' => today()->subDays(3)->toDateString(), 'order_client_id' => $this->client->id, 'discount_type' => 'fixed'];

        $this->put(route('admin.invoices.update', $dp), $form + ['items' => [['name' => 'Website', 'qty' => 1, 'price' => 3000000]]])
            ->assertSessionHasErrors('items');
        $this->assertEquals(2000000, $dp->fresh('items')->document_total);

        $this->put(route('admin.invoices.update', $dp), $form + ['notes' => 'Catatan baru', 'items' => [['name' => 'Website', 'qty' => 1, 'price' => 2000000]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Catatan baru', $dp->fresh()->notes);
        $this->get(route('admin.invoices.edit', $dp))->assertSee('dikunci');
    }

    public function test_payments_never_pull_a_project_status_back(): void
    {
        $order = Order::create(['order_client_id' => $this->client->id, 'client_name' => 'Resha', 'task_type' => 'Website', 'deadline' => today(), 'price' => 1, 'status' => 'Pending', 'payment_method' => 'QRIS']);
        $invoice = $this->invoice(1000000, 0, null, ['order_id' => $order->id]);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed']);
        $this->post(route('admin.invoices.payments.store', $invoice), ['amount' => 300000, 'paid_at' => today()->toDateString()]);
        $this->assertSame('Completed', $order->fresh()->status, 'a status set by hand stays');
        $this->assertNotNull($order->fresh()->payment_date, 'the DP date is still recorded');

        $other = Order::create(['order_client_id' => $this->client->id, 'client_name' => 'Resha', 'task_type' => 'App', 'deadline' => today(), 'price' => 1, 'status' => 'Pending', 'payment_method' => 'QRIS']);
        $second = $this->invoice(500000, 0, null, ['order_id' => $other->id]);
        $this->post(route('admin.invoices.payments.store', $second), ['amount' => 100000, 'paid_at' => today()->toDateString()]);
        $this->assertSame('Ongoing', $other->fresh()->status, 'payments still move a project forward');
    }

    public function test_invoice_list_query_count_does_not_grow_with_invoices(): void
    {
        $count = function (): int {
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            $this->get(route('admin.invoices.index'))->assertOk();

            return count(\Illuminate\Support\Facades\DB::getQueryLog());
        };

        foreach (range(1, 5) as $n) {
            $this->invoice(1000000, $n % 2 ? 500000 : 0);
        }
        $few = $count();
        foreach (range(1, 10) as $n) {
            $this->invoice(1000000, $n % 2 ? 500000 : 0);
        }
        $many = $count();

        $this->assertSame($few, $many, "queries: $few for 5 invoices, $many for 15");
        $this->assertLessThan(30, $many);
    }

    public function test_invoice_list_can_be_grouped_per_client(): void
    {
        $other = OrderClient::create(['name' => 'Santika', 'address' => 'Surabaya']);
        $dp = $this->invoice(2000000, 1000000, '2026-01-05');
        $this->invoice(600000, 0, '2026-01-10', ['order_client_id' => $other->id, 'client_name' => 'Santika']);
        $settlement = InvoiceSettlement::create($dp, today()->setDate(2026, 2, 20), 400000);
        // Without a client link: joins the client with that name, or groups by name.
        $loose = $this->invoice(100000, 100000, '2026-01-02', ['order_client_id' => null, 'client_name' => ' santika ']);
        $this->invoice(50000, 0, '2025-12-01', ['order_client_id' => null, 'client_name' => 'Budi']);
        $this->invoice(70000, 0, '2025-12-02', ['order_client_id' => null, 'client_name' => 'BUDI']);

        $response = $this->get(route('admin.invoices.index', ['group' => 'client']))->assertOk()
            ->assertSee('Kelompokkan per klien')->assertSee($loose->invoice_number);
        $groups = $response->viewData('invoices');

        $this->assertSame(3, $groups->total());
        $this->assertSame(['Resha', 'Santika', 'BUDI'], $groups->map(fn ($g) => $g->invoices->first()->client_name)->all());
        $this->assertSame([2, 2, 2], $groups->map(fn ($g) => $g->invoices->count())->all());
        $this->assertSame([2, 2, 2], $groups->map(fn ($g) => (int) $g->invoice_count)->all());
        $this->assertSame([$settlement->id, $dp->id], $groups[0]->invoices->pluck('id')->all(), 'newest first');
        $this->assertEquals(2000000, $groups[0]->total, 'DP + pelunasan is one deal');
        $this->assertEquals(1400000, $groups[0]->paid);
        $this->assertEquals($response->viewData('totals')['total'], $groups->sum('total'));
        $this->assertEquals($response->viewData('totals')['paid'], $groups->sum('paid'));

        // Combines with the other filters.
        $filtered = $this->get(route('admin.invoices.index', ['group' => 'client', 'status' => 'unpaid', 'q' => 'santika']))->assertOk()->viewData('invoices');
        $this->assertCount(1, $filtered);
        $this->assertCount(1, $filtered[0]->invoices);

        $this->get(route('admin.invoices.index', ['group' => 'client', 'q' => 'tidak ada']))->assertOk()->assertSee('Belum ada invoice.');
        $this->get(route('admin.invoices.index', ['group' => 'x']))->assertSessionHasErrors('group');
    }

    public function test_invoice_list_can_be_grouped_per_month_and_status(): void
    {
        $dp = $this->invoice(2000000, 1000000, '2026-01-05');
        $unpaid = $this->invoice(600000, 0, '2026-01-31');
        $settlement = InvoiceSettlement::create($dp, today()->setDate(2026, 2, 1), 1000000);
        $old = $this->invoice(300000, 100000, '2025-12-31');

        $months = $this->get(route('admin.invoices.index', ['group' => 'month']))->assertOk()->assertSee('Januari 2026')->assertSee('Resha')->viewData('invoices');
        $this->assertSame(['Februari 2026', 'Januari 2026', 'Desember 2025'], $months->pluck('label')->all());
        $this->assertSame([[$settlement->id], [$unpaid->id, $dp->id], [$old->id]], $months->map(fn ($g) => $g->invoices->pluck('id')->all())->all());
        $this->assertEquals(1600000, $months[1]->total, 'a settled DP counts only what was paid on it');

        $response = $this->get(route('admin.invoices.index', ['group' => 'status']))->assertOk();
        $statuses = $response->viewData('invoices');
        $this->assertSame(['Belum Bayar', 'DP', 'Lunas'], $statuses->pluck('label')->all());
        $this->assertSame([[$unpaid->id], [$dp->id, $old->id], [$settlement->id]], $statuses->map(fn ($g) => $g->invoices->pluck('id')->all())->all());
        foreach ([$months, $statuses] as $groups) {
            $this->assertEquals($response->viewData('totals')['total'], $groups->sum('total'));
            $this->assertEquals($response->viewData('totals')['paid'], $groups->sum('paid'));
        }
    }

    public function test_grouped_list_pages_by_client_and_keeps_the_filter(): void
    {
        foreach (range(1, 12) as $n) {
            $client = OrderClient::create(['name' => "Klien {$n}"]);
            foreach ([1, 2] as $day) {
                $this->invoice(100000, 0, sprintf('2026-%02d-%02d', $n, $day), ['order_client_id' => $client->id, 'client_name' => $client->name]);
            }
        }

        $first = $this->get(route('admin.invoices.index', ['group' => 'client']))->assertOk()->viewData('invoices');
        $this->assertCount(10, $first);
        $this->assertSame(12, $first->total());
        $this->assertStringContainsString('group=client', $first->nextPageUrl());

        $second = $this->get($first->nextPageUrl())->assertOk()->viewData('invoices');
        $this->assertSame(['Klien 2', 'Klien 1'], $second->map(fn ($g) => $g->invoices->first()->client_name)->all());
        $this->assertSame([2, 2], $second->map(fn ($g) => $g->invoices->count())->all());
    }

    public function test_existing_pairs_are_previewed_then_linked(): void
    {
        // A deal of 1.000.000: DP 500.000, then a second invoice that recorded the full price as paid.
        $dp = $this->invoice(1000000, 500000, '2025-08-08');
        $later = $this->invoice(1000000, 1000000, '2025-08-20');
        // Not a pair: different amount.
        $this->invoice(750000, 300000, '2025-09-01');
        $this->invoice(900000, 900000, '2025-09-10');

        $this->assertSame(['total' => 3650000.0, 'paid' => 2700000.0, 'unpaid' => ['total' => 0.0, 'count' => 0]], Invoice::summarize(Invoice::query()));

        $this->get(route('admin.invoices.index'))->assertSee('1 pasangan invoice DP + pelunasan');
        $this->get(route('admin.invoices.pairs'))->assertOk()
            ->assertSee($dp->invoice_number)->assertSee($later->invoice_number)->assertSee('Rp500.000');

        $this->post(route('admin.invoices.pairs.link'), ['pairs' => ["{$dp->id}-{$later->id}", '999-998']])->assertRedirect(route('admin.invoices.index'));

        $later = $later->fresh(['items', 'payments']);
        $this->assertSame($dp->id, $later->settles_invoice_id);
        $this->assertEquals(500000, (float) $later->paid_amount);
        $this->assertEquals(500000, $later->amount_due);
        $this->assertSame('paid', $later->status);
        $this->assertTrue($dp->fresh()->is_settled);

        // The 1.000.000 deal now counts once: 1.000.000 + 750.000 + 900.000.
        $this->assertSame(['total' => 2650000.0, 'paid' => 2200000.0, 'unpaid' => ['total' => 0.0, 'count' => 0]], Invoice::summarize(Invoice::query()));
        $this->assertCount(0, InvoiceSettlement::candidatePairs());
    }
}
