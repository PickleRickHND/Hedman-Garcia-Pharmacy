<?php

use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ReturnOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BillingService;
use App\Services\CashRegisterService;
use App\Services\ReturnService;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
| Matriz de autorización de la API: sin token → 401; con un rol sin permiso → 403.
| Los registros existen de verdad para que la respuesta venga del middleware y no de un 404
| del route model binding.
*/

/** Rutas públicas de la API: las únicas que pueden prescindir de auth:sanctum. */
const RUTAS_API_PUBLICAS = ['api/login', 'api/forgot-password', 'api/reset-password'];

/**
 * @return array<string, int>
 */
function fixturesAutorizacion(): array
{
    test()->seed(PaymentMethodSeeder::class);

    $admin = createUserWithRole('Administrador');
    test()->actingAs($admin);

    $product = Product::factory()->create(['stock' => 50, 'price' => 100]);
    $invoice = app(BillingService::class)->issueInvoice(
        seller: $admin,
        lineItems: [['product_id' => $product->id, 'quantity' => 2]],
        customer: ['customer_name' => 'Cliente Matriz', 'customer_rtn' => null],
        paymentMethod: PaymentMethod::first(),
    );
    $return = app(ReturnService::class)->processReturn(
        $invoice,
        $admin,
        'Devolución de prueba',
        [['invoice_item_id' => $invoice->items->first()->id, 'quantity' => 1]],
    );
    $register = app(CashRegisterService::class)->open($admin, 100);

    // Las peticiones de la matriz deben autenticarse solo con el token que fije cada caso.
    app('auth')->forgetGuards();

    return [
        'product' => $product->id,
        'supplier' => Supplier::create(['name' => 'Proveedor Matriz'])->id,
        'category' => Category::create(['name' => 'Categoría Matriz'])->id,
        'customer' => Customer::create(['name' => 'Cliente Matriz'])->id,
        'invoice' => $invoice->id,
        'return' => $return->id,
        'register' => $register->id,
        'user' => createUserWithRole('Cajero')->id,
    ];
}

function rutaConIds(string $uri, array $ids): string
{
    return '/'.preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($ids) {
        $clave = $m[1] === 'cashRegister' ? 'register' : $m[1];

        return (string) ($ids[$clave] ?? 1);
    }, $uri);
}

it('toda ruta de la API fuera de login y recuperación exige auth:sanctum', function () {
    $sinAuth = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => str_starts_with($r->uri(), 'api/'))
        ->reject(fn (RoutingRoute $r) => in_array($r->uri(), RUTAS_API_PUBLICAS, true))
        ->reject(fn (RoutingRoute $r) => in_array('auth:sanctum', $r->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $r) => implode('|', $r->methods()).' '.$r->uri())
        ->values()
        ->all();

    expect($sinAuth)->toBe([]);
});

it('responde 401 sin token en todas las rutas protegidas', function () {
    $ids = fixturesAutorizacion();

    $rutas = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => str_starts_with($r->uri(), 'api/'))
        ->reject(fn (RoutingRoute $r) => in_array($r->uri(), RUTAS_API_PUBLICAS, true));

    expect($rutas)->not->toBeEmpty();

    $fallos = [];
    foreach ($rutas as $ruta) {
        $metodo = collect($ruta->methods())->reject(fn ($m) => $m === 'HEAD')->first();
        $status = $this->json($metodo, rutaConIds($ruta->uri(), $ids))->status();
        if ($status !== 401) {
            $fallos[] = "{$metodo} {$ruta->uri()} → {$status}";
        }
    }

    expect($fallos)->toBe([]);
});

dataset('rutas solo Administrador', [
    'crear producto' => ['POST', 'api/products'],
    'editar producto' => ['PUT', 'api/products/{product}'],
    'borrar producto' => ['DELETE', 'api/products/{product}'],
    'crear proveedor' => ['POST', 'api/suppliers'],
    'editar proveedor' => ['PUT', 'api/suppliers/{supplier}'],
    'borrar proveedor' => ['DELETE', 'api/suppliers/{supplier}'],
    'crear categoría' => ['POST', 'api/categories'],
    'editar categoría' => ['PUT', 'api/categories/{category}'],
    'borrar categoría' => ['DELETE', 'api/categories/{category}'],
    'anular factura' => ['POST', 'api/invoices/{invoice}/void'],
    'crear devolución' => ['POST', 'api/returns'],
    'reporte de ventas' => ['GET', 'api/reports/sales'],
    'reporte de productos' => ['GET', 'api/reports/products'],
    'reporte de inventario' => ['GET', 'api/reports/inventory'],
    'listar usuarios' => ['GET', 'api/users'],
    'listar roles' => ['GET', 'api/roles'],
    'ver usuario' => ['GET', 'api/users/{user}'],
    'crear usuario' => ['POST', 'api/users'],
    'editar usuario' => ['PUT', 'api/users/{user}'],
    'borrar usuario' => ['DELETE', 'api/users/{user}'],
]);

dataset('rutas de Administrador o Cajero', [
    'crear cliente' => ['POST', 'api/customers'],
    'editar cliente' => ['PUT', 'api/customers/{customer}'],
    'borrar cliente' => ['DELETE', 'api/customers/{customer}'],
    'métodos de pago' => ['GET', 'api/payment-methods'],
    'listar facturas' => ['GET', 'api/invoices'],
    'ver factura' => ['GET', 'api/invoices/{invoice}'],
    'emitir factura' => ['POST', 'api/invoices'],
    'PDF de factura' => ['GET', 'api/invoices/{invoice}/pdf'],
    'listar cajas' => ['GET', 'api/cash-registers'],
    'caja actual' => ['GET', 'api/cash-registers/current'],
    'ver caja' => ['GET', 'api/cash-registers/{cashRegister}'],
    'abrir caja' => ['POST', 'api/cash-registers/open'],
    'cerrar caja' => ['POST', 'api/cash-registers/{cashRegister}/close'],
    'listar devoluciones' => ['GET', 'api/returns'],
    'ver devolución' => ['GET', 'api/returns/{return}'],
    'kardex' => ['GET', 'api/stock-movements'],
]);

it('niega al Cajero las rutas de Administrador (403)', function (string $metodo, string $uri) {
    $ids = fixturesAutorizacion();
    Sanctum::actingAs(createUserWithRole('Cajero'));

    $this->json($metodo, rutaConIds($uri, $ids))->assertForbidden();
})->with('rutas solo Administrador');

it('niega al Invitado las rutas de Administrador (403)', function (string $metodo, string $uri) {
    $ids = fixturesAutorizacion();
    Sanctum::actingAs(createUserWithRole('Invitado'));

    $this->json($metodo, rutaConIds($uri, $ids))->assertForbidden();
})->with('rutas solo Administrador');

it('niega al Invitado las rutas de ventas, caja y devoluciones (403)', function (string $metodo, string $uri) {
    $ids = fixturesAutorizacion();
    Sanctum::actingAs(createUserWithRole('Invitado'));

    $this->json($metodo, rutaConIds($uri, $ids))->assertForbidden();
})->with('rutas de Administrador o Cajero');

it('niega a un usuario sin rol las rutas de ventas (403)', function () {
    $ids = fixturesAutorizacion();
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/invoices')->assertForbidden();
    $this->postJson('/api/cash-registers/open', ['opening_amount' => 0])->assertForbidden();
    $this->postJson("/api/invoices/{$ids['invoice']}/void", ['reason' => 'sin rol'])->assertForbidden();
});

it('un 403 no deja efectos: el Cajero no borra productos, no anula facturas ni crea devoluciones', function () {
    $ids = fixturesAutorizacion();
    Sanctum::actingAs(createUserWithRole('Cajero'));

    $this->deleteJson("/api/products/{$ids['product']}")->assertForbidden();
    $this->postJson("/api/invoices/{$ids['invoice']}/void", ['reason' => 'Intento de cajero'])->assertForbidden();
    $this->postJson('/api/returns', [
        'invoice_id' => $ids['invoice'],
        'reason' => 'Intento de cajero',
        'items' => [['invoice_item_id' => Invoice::find($ids['invoice'])->items->first()->id, 'quantity' => 1]],
    ])->assertForbidden();

    expect(Product::find($ids['product']))->not->toBeNull()
        ->and(Invoice::find($ids['invoice'])->status)->toBe(Invoice::STATUS_EMITTED)
        ->and(ReturnOrder::count())->toBe(1)
        ->and(CashRegister::count())->toBe(1);
});
