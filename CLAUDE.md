# CLAUDE.md — Hedman & Garcia Pharmacy

Guía para trabajar en este repositorio. Idioma del proyecto: **español** (UI, comentarios, mensajes de commit).

**Tipo de proyecto: A** (POS e inventario con usuarios y dinero; ver §5 del `CLAUDE.md` global). Rama de deploy: `production`.

## Estructura del repositorio (3 partes)

| Carpeta | Qué es | Estado |
|---|---|---|
| Raíz (`/`) | Sistema **legacy** en PHP plano (sin framework) + MySQLi + Bootstrap/jQuery | Histórico, no se desarrolla |
| `pharmacy-app/` | Backend **Laravel 13** (API REST headless + Livewire legado) | Activo — la API es la fuente de verdad |
| `pharmacy-frontend/` | Frontend **Angular 22** (SPA que consume la API) | Activo — módulos de negocio completos |

La migración en curso: de **Laravel + Livewire** a **Laravel API (headless) + Angular SPA**. El Livewire de `pharmacy-app/` sigue funcionando en paralelo; la API y el frontend Angular son el camino nuevo. Ver [docs/MIGRATION_PLAN.md](docs/MIGRATION_PLAN.md) para el plan completo y el estado.

## Stack

- **Backend:** PHP 8.4.1+, Laravel 13.48, Sanctum 4.3 (token Bearer), spatie/laravel-permission 8.3, Livewire 4.4, Volt 1.11, dompdf 3.1 y MySQL. Lógica de negocio en `app/Services/` (BillingService, InventoryService, CashRegisterService, ReturnService, ReportService, NotificationService).
- **Frontend:** Node.js 24 LTS, Angular 22.3 standalone, TypeScript 6.0, RxJS 7.8 y SCSS, con routing lazy y guards. Sin librería de componentes; UI propia con tokens en `src/styles.scss`. Gráficos con `BarChart` propio.
- **Testing:** Pest (backend, incluye tests de la API en `tests/Feature/Api/`; SQLite en memoria en local y la misma suite contra MySQL 8.0 en CI), Vitest con jsdom vía `@angular/build:unit-test` (unit frontend, `HttpTestingController`), Playwright **versionado** (`pharmacy-frontend/e2e/`, configuración `e2e` → :8001) cubriendo login + flujos críticos.
- **Marca:** monograma **HG** (teal `#12a594 → #0b6557`). Assets en `pharmacy-frontend/public/` (`logo.png`, `favicon.ico`, `apple-touch-icon.png`); login y sidebar usan el logo.

## Comandos

**Backend** (`cd pharmacy-app`):
```bash
php artisan serve --port=8001     # ⚠ usar 8001: el 8000 lo ocupa el proyecto petlab
php artisan route:list --path=api # listar rutas API
php -l <archivo.php>              # verificar sintaxis
php artisan test                  # Pest con SQLite en memoria
./vendor/bin/pint --test          # estilo (Pint, preset laravel)
php artisan tinker --execute="…"  # consultas rápidas
```

**Frontend** (`cd pharmacy-frontend`):
```bash
NG_CLI_ANALYTICS=false npm run build -- --configuration development      # verificar compilación
NG_CLI_ANALYTICS=false npx ng serve --configuration e2e --port 4200      # dev server apuntando a :8001 (no toca environment.ts)
NG_CLI_ANALYTICS=false npm run test:unit                                 # unit (Vitest + jsdom, sin navegador)
npm run e2e                                                              # E2E Playwright (levanta backend :8001 + Angular)
```
`ng` no está global; usar `npx` o los scripts npm. Los dos proyectos Node están fijados en Node.js 24 LTS mediante `.nvmrc` y `engines`.

## Entorno local (importante)

- **MySQL:** configura host, usuario, contraseña y la base `pharmacy` exclusivamente mediante `pharmacy-app/.env`. La base legacy es `FarmaciaHG`. Nunca escribas credenciales en documentación o archivos rastreados.
- **Puerto 8000 ocupado por petlab** (`/Development/petlabhn`). Para correr/probar la farmacia: backend en **8001**. `ng serve --configuration e2e` apunta la API a :8001 vía `fileReplacements` (`environment.e2e.ts`) **sin tocar** `environment.ts`. Nunca matar el server de petlab.
- **CORS:** el backend permite el origen del frontend vía `FRONTEND_URL` (`.env`, default `http://localhost:4200`).
- **Usuarios:** `admin@pharmacy.hn` (rol Administrador). Roles: **Administrador**, **Cajero**. Para pruebas E2E se crea un usuario demo temporal y se borra al final.

## Convenciones del dominio

- **Moneda:** Lempira (HNL). En el frontend: `Intl.NumberFormat('es-HN', {style:'currency', currency:'HNL'})`.
- **ISV:** 15% (`config('pharmacy.tax.isv_rate')`). Los totales se calculan en el backend (`BillingService`); el POS muestra un preview con la misma fórmula.
- **Roles en API:** escritura de catálogo/productos/proveedores/categorías/usuarios/reportes = `Administrador`; ventas/caja/devoluciones (lectura+algunas escrituras) = `Administrador|Cajero`; anular factura y crear devolución = solo `Administrador`. Aplicado con middleware `role:` en rutas y `roleGuard` en Angular.

## Patrón de módulos del frontend (replicable)

Cada módulo de negocio sigue: `core/models/<x>.model.ts` + `features/<x>/<x>.service.ts` + `features/<x>/list/` (tabla, búsqueda con debounce, paginación, borrado con `ConfirmDialog`) + `features/<x>/form/` (alta/edición, mapeo de errores 422). Componentes compartidos en `shared/`: `Icon`, `ToastService`+`ToastHost`, `ConfirmDialog`, `Pagination`. Estilos comunes de listado/formulario en `styles.scss` (`.page-head`, `.toolbar`, `.table-card`, `.form-grid`, etc.).

**Reactividad:** no usar `FormControl.valid` dentro de un `computed` (no es señal). Para habilitar botones según validez, derivar con `toSignal(control.valueChanges)`.

## Verificación

- **Backend:** `php -l` + `./vendor/bin/pint --test` + `php artisan route:list` + `php artisan test` (305 tests; los de la API viven en `tests/Feature/Api/`). Las pruebas usan SQLite en memoria y necesitan el manifest de Vite: correr antes `npm ci && npm run build` en `pharmacy-app/`. Si el cambio toca consultas, montos, FKs o migraciones, correr también la suite contra MySQL 8.0 (ver § CI) con `DB_CONNECTION=mysql DB_HOST=… DB_PORT=… DB_DATABASE=pharmacy_testing DB_USERNAME=… DB_PASSWORD=… php artisan test` sobre una base desechable, nunca la `pharmacy` local.
- **Frontend:** `npm run build -- --configuration development` + `npm run test:unit` (59 pruebas, Vitest). E2E: harness **versionado** `npm run e2e` (6 escenarios; `global-setup`/`teardown` crean y borran usuario demo + productos `E2E-*`). En headless el click sobre `button[type=submit]` no siempre propaga; usar `form.requestSubmit()` o `window.ng.getComponent(host)`. Para smoke ad-hoc, limpiar datos y artefactos temporales.
- **Dependencias:** si cambiaron, además `composer audit --locked` (en `pharmacy-app/` y en la raíz) y `npm audit` (en `pharmacy-app/` y `pharmacy-frontend/`). Deben quedar en cero: el CI falla con cualquier hallazgo.

## CI

`.github/workflows/ci.yml` corre en cada `pull_request` y en cada `push` a `production`. Checks (nombres exactos para el ruleset):

| Check | Qué corre |
|---|---|
| `Backend (SQLite)` | `composer validate`, `composer install`, `composer audit --locked` (pharmacy-app y raíz), `php -l`, Pint, `npm ci` + `npm audit` + build de Vite, `php artisan route:list --path=api`, `php artisan test` |
| `Backend (MySQL 8.0)` | La suite de Pest contra un servicio MySQL 8.0 en el runner (integración con el motor de producción) |
| `Frontend` | `npm ci`, `npm audit`, build de producción, `npm run test:unit` (Vitest) |
| `E2E (Playwright)` | MySQL 8.0 con `migrate --seed`, `npm run e2e` (Playwright levanta la API en :8001 y Angular en :4200) |
| `Secretos (gitleaks)` | gitleaks sobre los commits del PR o del push |

**Gate:** no se mergea ni se pushea a `production` sin el CI en verde. Con PR: `gh pr checks <n> --watch` antes de `gh pr merge`. Con push directo: CI verde en la rama de origen antes del push y `gh run watch` del run que dispare. Saltarlo solo con instrucción explícita del dueño para ese merge o push (hotfix urgente, solo docs con `[skip ci]`, Actions caído) y decirlo en el reporte. El repo es público, así que admite un ruleset en `production` que exija estos checks.

## Git

- Rama principal: `production`. Antes de trabajar, verifica la rama actual con `git branch --show-current`; no asumas una rama de trabajo.
- Conventional Commits en español. **No** incluir footer "Generated with Claude Code" ni "Co-Authored-By".
- Escanear secretos antes de commitear; `.env` está ignorado.
