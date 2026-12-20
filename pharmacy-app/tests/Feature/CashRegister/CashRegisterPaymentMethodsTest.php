<?php

use App\Models\PaymentMethod;
use App\Models\Product;
use Database\Seeders\PaymentMethodSeeder;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed(PaymentMethodSeeder::class);
});

it('el arqueo resuelve los métodos de pago vigentes en cada cierre (regresión: caché estático)', function () {
    Sanctum::actingAs(createUserWithRole('Cajero'));
    $p = Product::factory()->create(['price' => 100.00, 'stock' => 10]);

    $cerrarConUnaVentaEnEfectivo = function () use ($p) {
        $registerId = $this->postJson('/api/cash-registers/open', ['opening_amount' => 0])->json('data.id');
        $this->postJson('/api/invoices', [
            'customer_name' => 'Cliente Arqueo',
            'payment_method_id' => PaymentMethod::where('name', 'Efectivo')->value('id'),
            'items' => [['product_id' => $p->id, 'quantity' => 1]],
        ])->assertCreated();

        return $this->postJson("/api/cash-registers/{$registerId}/close", ['actual_amount' => 100]);
    };

    $cerrarConUnaVentaEnEfectivo()->assertOk()->assertJsonPath('data.total_cash', '100.00');

    // "Efectivo" pasa a ser otro registro (otro id), como ocurre entre bases o tras recrear el catálogo.
    PaymentMethod::where('name', 'Efectivo')->update(['name' => 'Efectivo (anterior)']);
    PaymentMethod::create(['name' => 'Efectivo', 'is_active' => true]);

    $this->travel(1)->minutes();

    $cerrarConUnaVentaEnEfectivo()->assertOk()
        ->assertJsonPath('data.total_cash', '100.00')
        ->assertJsonPath('data.expected_amount', '100.00')
        ->assertJsonPath('data.difference', '0.00');
});
