<?php

use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Product;
use Database\Seeders\PaymentMethodSeeder;
use Laravel\Sanctum\Sanctum;

/*
| Montos de facturación, devoluciones y arqueo vía API, con valores exactos.
| Los precios incluyen ISV (15%): subtotal = round(total / 1.15, 2) y tax = total - subtotal.
*/

beforeEach(function () {
    $this->seed(PaymentMethodSeeder::class);
});

function metodoDePago(string $nombre): int
{
    return PaymentMethod::where('name', $nombre)->value('id');
}

it('calcula subtotal, ISV, descuento y total exactos de una factura con descuento por línea', function () {
    Sanctum::actingAs(createUserWithRole('Administrador'));
    $a = Product::factory()->create(['price' => 115.00, 'stock' => 10]);
    $b = Product::factory()->create(['price' => 57.50, 'stock' => 10]);

    $response = $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Montos',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [
            ['product_id' => $a->id, 'quantity' => 2, 'discount_percent' => 10],
            ['product_id' => $b->id, 'quantity' => 3],
        ],
    ]);

    // Bruto 230.00 + 172.50 = 402.50; descuento 10% de 230.00 = 23.00; total 379.50.
    $response->assertCreated()
        ->assertJsonPath('data.discount_total', '23.00')
        ->assertJsonPath('data.total', '379.50')
        ->assertJsonPath('data.subtotal', '330.00')
        ->assertJsonPath('data.tax', '49.50')
        ->assertJsonPath('data.items.0.unit_price', '115.00')
        ->assertJsonPath('data.items.0.discount_percent', '10.00')
        ->assertJsonPath('data.items.0.discount_amount', '23.00')
        ->assertJsonPath('data.items.0.subtotal', '207.00')
        ->assertJsonPath('data.items.1.discount_amount', '0.00')
        ->assertJsonPath('data.items.1.subtotal', '172.50');

    // Lo persistido coincide con la respuesta.
    $invoice = Invoice::findOrFail($response->json('data.id'));
    expect($invoice->subtotal)->toBe('330.00')
        ->and($invoice->tax)->toBe('49.50')
        ->and($invoice->discount_total)->toBe('23.00')
        ->and($invoice->total)->toBe('379.50')
        ->and($a->fresh()->stock)->toBe(8)
        ->and($b->fresh()->stock)->toBe(7);
});

it('redondea a centavos sin perder un centavo entre subtotal e ISV', function () {
    Sanctum::actingAs(createUserWithRole('Administrador'));
    $p = Product::factory()->create(['price' => 33.33, 'stock' => 10]);

    // Bruto 99.99; descuento 7.5% = 7.49925 → 7.50; total 92.49; subtotal 92.49 / 1.15 = 80.426 → 80.43; ISV 12.06.
    $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Redondeo',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id, 'quantity' => 3, 'discount_percent' => 7.5]],
    ])->assertCreated()
        ->assertJsonPath('data.discount_total', '7.50')
        ->assertJsonPath('data.total', '92.49')
        ->assertJsonPath('data.subtotal', '80.43')
        ->assertJsonPath('data.tax', '12.06');
});

it('ignora el descuento que envía un Cajero (solo el Administrador puede descontar)', function () {
    Sanctum::actingAs(createUserWithRole('Cajero'));
    $p = Product::factory()->create(['price' => 115.00, 'stock' => 10]);

    $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Cajero',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id, 'quantity' => 2, 'discount_percent' => 25]],
    ])->assertCreated()
        ->assertJsonPath('data.discount_total', '0.00')
        ->assertJsonPath('data.items.0.discount_percent', '0.00')
        ->assertJsonPath('data.total', '230.00')
        ->assertJsonPath('data.subtotal', '200.00')
        ->assertJsonPath('data.tax', '30.00');
});

it('limita el descuento del Administrador al máximo configurado (30%)', function () {
    Sanctum::actingAs(createUserWithRole('Administrador'));
    $p = Product::factory()->create(['price' => 100.00, 'stock' => 10]);

    $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Tope',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id, 'quantity' => 1, 'discount_percent' => 50]],
    ])->assertCreated()
        ->assertJsonPath('data.items.0.discount_percent', '30.00')
        ->assertJsonPath('data.discount_total', '30.00')
        ->assertJsonPath('data.total', '70.00');
});

it('rechaza descuentos fuera de 0–100 y cantidades no positivas (422) sin facturar', function (array $linea) {
    Sanctum::actingAs(createUserWithRole('Administrador'));
    $p = Product::factory()->create(['price' => 100.00, 'stock' => 10]);

    $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Inválido',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id] + $linea],
    ])->assertUnprocessable();

    expect(Invoice::count())->toBe(0)
        ->and($p->fresh()->stock)->toBe(10);
})->with([
    'descuento negativo' => [['quantity' => 1, 'discount_percent' => -5]],
    'descuento sobre 100' => [['quantity' => 1, 'discount_percent' => 150]],
    'cantidad cero' => [['quantity' => 0]],
    'cantidad negativa' => [['quantity' => -2]],
]);

it('no factura ni descuenta stock si una línea excede el inventario (rollback completo)', function () {
    Sanctum::actingAs(createUserWithRole('Cajero'));
    $ok = Product::factory()->create(['price' => 10.00, 'stock' => 10]);
    $escaso = Product::factory()->create(['price' => 10.00, 'stock' => 1]);

    $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Sin Stock',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [
            ['product_id' => $ok->id, 'quantity' => 3],
            ['product_id' => $escaso->id, 'quantity' => 2],
        ],
    ])->assertUnprocessable();

    expect(Invoice::count())->toBe(0)
        ->and($ok->fresh()->stock)->toBe(10)
        ->and($escaso->fresh()->stock)->toBe(1);
});

it('reembolsa el precio efectivo con descuento al devolver parte de una línea', function () {
    Sanctum::actingAs(createUserWithRole('Administrador'));
    $p = Product::factory()->create(['price' => 115.00, 'stock' => 10]);

    $invoice = $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Devolución',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id, 'quantity' => 2, 'discount_percent' => 10]],
    ])->assertCreated()->json('data');

    // Línea: 2 × 115.00 − 10% = 207.00 → precio efectivo 103.50 por unidad.
    $this->postJson('/api/returns', [
        'invoice_id' => $invoice['id'],
        'reason' => 'Producto dañado',
        'items' => [['invoice_item_id' => $invoice['items'][0]['id'], 'quantity' => 1]],
    ])->assertCreated()
        ->assertJsonPath('data.total_refund', '103.50');

    expect($p->fresh()->stock)->toBe(9);
});

it('anular una factura por API devuelve el stock y la deja fuera del arqueo', function () {
    $admin = createUserWithRole('Administrador');
    Sanctum::actingAs($admin);
    $p = Product::factory()->create(['price' => 50.00, 'stock' => 10]);

    $this->postJson('/api/cash-registers/open', ['opening_amount' => 200])->assertCreated();

    $anulada = $this->postJson('/api/invoices', [
        'customer_name' => 'Cliente Anulado',
        'payment_method_id' => metodoDePago('Efectivo'),
        'items' => [['product_id' => $p->id, 'quantity' => 2]],
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/invoices/{$anulada}/void", ['reason' => 'Error de digitación'])
        ->assertOk()
        ->assertJsonPath('data.status', Invoice::STATUS_VOIDED);

    expect($p->fresh()->stock)->toBe(10);

    $registerId = $this->getJson('/api/cash-registers/current')->json('data.id');

    $this->postJson("/api/cash-registers/{$registerId}/close", ['actual_amount' => 200])
        ->assertOk()
        ->assertJsonPath('data.total_sales', '0.00')
        ->assertJsonPath('data.expected_amount', '200.00')
        ->assertJsonPath('data.difference', '0.00')
        ->assertJsonPath('data.voided_count', 1);
});

it('cierra la caja con esperado, diferencia y totales por método exactos', function () {
    Sanctum::actingAs(createUserWithRole('Cajero'));
    $p = Product::factory()->create(['price' => 57.50, 'stock' => 50]);

    $registerId = $this->postJson('/api/cash-registers/open', ['opening_amount' => 500])
        ->assertCreated()
        ->json('data.id');

    $vender = fn (string $metodo, int $cantidad) => $this->postJson('/api/invoices', [
        'customer_name' => "Cliente {$metodo}",
        'payment_method_id' => metodoDePago($metodo),
        'items' => [['product_id' => $p->id, 'quantity' => $cantidad]],
    ])->assertCreated();

    $vender('Efectivo', 2);            // 115.00
    $vender('Efectivo', 1);            //  57.50
    $vender('Tarjeta de Credito', 3);  // 172.50
    $vender('Transferencia', 4);       // 230.00

    // Esperado en efectivo = 500.00 + 172.50 = 672.50; contado 670.00 → faltan 2.50.
    $this->postJson("/api/cash-registers/{$registerId}/close", ['actual_amount' => 670.00])
        ->assertOk()
        ->assertJsonPath('data.total_sales', '575.00')
        ->assertJsonPath('data.total_cash', '172.50')
        ->assertJsonPath('data.total_card', '172.50')
        ->assertJsonPath('data.total_transfer', '230.00')
        ->assertJsonPath('data.expected_amount', '672.50')
        ->assertJsonPath('data.actual_amount', '670.00')
        ->assertJsonPath('data.difference', '-2.50')
        ->assertJsonPath('data.invoices_count', 4);
});
