# Hedman-Garcia Pharmacy

## CI, auditorías y pruebas de tipo A, 2026-12-20

Estado: rama `feature/ci-y-pruebas`, PR abierto contra `production` (sin mergear).

### CI

- `.github/workflows/ci.yml` en `pull_request` y `push` a `production`, con `permissions: contents: read`, `concurrency` y cachés de Composer, npm y Playwright.
- Checks: `Backend (SQLite)`, `Backend (MySQL 8.0)`, `Frontend`, `E2E (Playwright)` y `Secretos (gitleaks)`. Detalle y gate en `CLAUDE.md` § CI.
- PHP 8.4 en CI (mínimo de `composer.json`); MySQL 8.0 como servicio (la versión de la instalación local de desarrollo).

### Dependencias

- Backend: `composer update` acotado a los paquetes con avisos (Laravel 13.35 → 13.48, Symfony 8.1 → 8.2, Guzzle, Livewire 4.4.13, Carbon, CommonMark, phpdotenv, PHPUnit 13.4.5 y Pest 5.3.5). `composer audit` en cero.
- Assets de Livewire: Vite 8.3.4 → 8.3.7 (crítica GHSA-p4f5-76q4-ffq7), follow-redirects y postcss-selector-parser vía `npm audit fix`.
- Frontend: Angular 22.2 → 22.3 (trae Vite 8.3.8 y corrige la crítica y semver) y `npm audit fix` para el resto.
- Karma → Vitest: `glob` (moderada, sin versión corregida en la rama 7) solo llegaba por Karma, que está deprecado. El builder pasó a `@angular/build:unit-test` con Vitest 5.1 y jsdom; las 59 pruebas se conservaron con cambios mínimos (`toBeTrue/False` → `toBe`, `jasmine.createSpy` → `vi.fn`).
- Dependabot sigue desactivado a propósito (commit `e602e38`).

### Decisiones técnicas

- La suite de Pest no cambia de motor en local (SQLite en memoria); el CI la corre además contra MySQL 8.0. Esa corrida destapó dos problemas que SQLite ocultaba:
  - `CashRegisterService` cacheaba los IDs de métodos de pago en una variable `static`; en un proceso largo el arqueo usaba IDs de otra base y dejaba los totales en cero. Ahora el caché es por instancia (con prueba de regresión).
  - Varias pruebas facturaban sin usuario autenticado y el kardex caía en `auth()->id() ?? 1`, que solo existía porque SQLite reinicia los IDs. Ahora autentican al vendedor como en producción.
- Pint (preset laravel) se aplicó a todo `pharmacy-app/` en un commit de solo estilo y ahora es gate del CI.

### Pruebas agregadas

- `tests/Feature/Api/AuthApiTest.php`: login, token, `/api/me`, logout que revoca el token y rate limiting del login (5 intentos por correo + IP).
- `tests/Feature/Api/ApiAuthorizationTest.php`: toda ruta `/api` fuera de login/recuperación exige `auth:sanctum`; 401 sin token en todas; 403 por rol (Cajero e Invitado) en las rutas de Administrador y de ventas/caja/devoluciones; un 403 no deja efectos.
- `tests/Feature/Api/InvoiceAmountsApiTest.php`: subtotal, ISV, descuento y total exactos; redondeo a centavos; descuento del Cajero ignorado; tope de 30%; validaciones; rollback por stock; reembolso con descuento; anulación fuera del arqueo; arqueo con esperado, diferencia y totales por método.
- `tests/Feature/CashRegister/CashRegisterPaymentMethodsTest.php`: regresión del caché estático.

### Hallazgos abiertos (sin corregir en este cambio)

- Login API sin limitador por IP: el bloqueo es por correo + IP, así que una IP puede probar una contraseña contra muchas cuentas (password spraying). Falta un `throttle` por IP en `POST /api/login`.
- `UserSeeder` crea cuentas con contraseñas fijas (`admin123`, `cajero123`) en un repo público y sin `must_change_password`.
- La API deja leer clientes (RTN, teléfono, correo), proveedores y categorías a cualquier usuario autenticado, incluido `Invitado`; el Livewire los restringe por rol.
- Montos con `float` y `round()` en `BillingService`, `ReturnService` y `CashRegisterService` (ASVS pide aritmética decimal exacta). Ejemplo: 3 × 1.11 con 5% de descuento cobra 3.16 y la devolución total reembolsa 3.15.
- `InventoryService` atribuye el movimiento al usuario 1 si no hay sesión (`auth()->id() ?? 1`).

## Technology refresh, 2026-08-30

Status: committed in `890855a` (2026-08-30). Push only with the owner's authorization.

### Runtime and dependencies

- Legacy PHP: PHP 8.2-compatible metadata and SendGrid 8.1.11.
- Backend: PHP 8.4+, Laravel 13.29, Sanctum 4.3, Spatie Permission 8.3, Pest 5.1, PHPUnit 13.3, Livewire 3.8 and Volt 1.11.
- Backend assets: Node.js 24 LTS, npm 11, Vite 8.2, Laravel Vite Plugin 3.2, Axios 1.20 and Tailwind CSS 3.4.
- Frontend: Node.js 24 LTS, npm 11, Angular 22.1, TypeScript 6.0, RxJS 7.8, Zone.js 0.16, Jasmine 6.3 and Playwright 1.62.
- Composer and npm audits report zero known vulnerabilities in all three dependency trees.

### Compatibility decisions

- Laravel migrated incrementally from 11 to 12 and then 13.
- Angular migrated incrementally from 20 to 21 and then 22 through official CLI migrations.
- Session serialization remains `php` to preserve active sessions. Moving to JSON is a separate rollout because it invalidates existing sessions.
- Arbitrary PHP class deserialization from cache is disabled.
- Sanctum uses Laravel 13's `PreventRequestForgery` middleware.
- Livewire 3 and Volt 1 remain because they support Laravel 13 and represent a transitional UI while Angular is the target frontend.
- Tailwind 3 remains on the Livewire frontend to avoid an unrelated visual migration.
- No database migration or remote configuration change is part of this refresh.

### Verification record

- Legacy Composer validation and audit pass.
- Backend Composer validation and audit pass; el inventario contiene 51 rutas API.
- Backend: 222 tests and 601 assertions pass against SQLite in memory.
- Backend Vite build passes and its npm audit is clean.
- Angular development build passes.
- Angular: 59 Karma/Jasmine tests pass.
- Playwright: 6 critical scenarios pass; teardown confirms no residual invoices, movements, products or demo user.
- Angular npm audit is clean.
- Browser verification: login renders correctly at 1440x900 and an emulated 390x844 mobile viewport, with no console warnings or errors, broken images, overlays or horizontal overflow.

### Known external warning

The workstation PHP configuration still declares deprecated session INI settings. They are outside this repository and do not fail the application or test suite.

### Rollback

Revert commit `890855a`. Dependency and configuration changes are additive to source control and do not mutate production data.
