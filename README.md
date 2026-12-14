# POS System Management — Backend API (`pos-backend`)

RESTful backend API for a full-stack **Point of Sale (POS) & Retail Back-Office Management System** built with **Laravel 13**, **PHP 8.2+**, and **Laravel Sanctum 4**, localized for Cambodia (**USD / KHR** dual currency, **KHQR**, **ABA PayWay**, **EMV Card**, **Gift Cards**, and **English / Khmer** settings).

> **Frontend Companion Repository:** [VibolSen/pos-frontend](https://github.com/VibolSen/pos-frontend)

---

## Key Features

- **Authentication & Fast Terminal Access**
  - Token-based authentication via Laravel Sanctum (`POST /api/v1/auth/login`, `/me`, `/auth/logout`)
  - Fast cashier PIN login & switch (`POST /api/v1/auth/pin-login`) and supervisor PIN override (`POST /api/v1/auth/verify-pin`)
  - Biometric / Passkey terminal enrollment & unlock (`GET/POST /api/v1/auth/biometrics`, `POST /api/v1/auth/biometric-login`)
  - **Remote QR Supervisor Override** (`POST /api/v1/auth/override-requests`, `GET /api/v1/auth/override-requests/{token}`, `POST .../approve`)
- **Security Hardening & Dynamic Session Governance**
  - Configurable brute-force login / PIN / biometric lockout (`429`), failed-attempt audit logging, dynamic password strength rules, Sanctum token expiration, single-session enforcement, and validated IP allowlist (`SecurityService` + `SecurityHeaders` HTTP hardening middleware)
  - Active session management & revocation (`GET/DELETE /api/v1/security/sessions`, `POST /api/v1/security/sessions/revoke-all`) and live security alerts (`GET /api/v1/security/alerts`)
- **MinIO Object Storage (All Dynamic Images)**
  - S3-compatible MinIO (`pos-media` bucket) via `league/flysystem-aws-s3-v3` (`MinioMediaService`)
  - `POST/DELETE /api/v1/uploads/image` (products, brands, logos, khqr, avatars — JPG/PNG/WebP only) and self-service `POST/DELETE /api/v1/me/avatar` for all roles
  - Strict MinIO-only URL validation with automatic orphan object cleanup on replace/delete
- **Dynamic RBAC (8 Built-in Roles + Custom Roles, 19 Capabilities)**
  - Roles: `super_admin`, `admin`, `outlet_manager`, `supervisor`, `cashier`, `inventory_clerk`, `accountant`, `customer`
  - Editable permission matrix persisted in the `roles` table (`GET/PUT /api/v1/roles/permissions/{role}`)
- **POS Checkout, Multi-Unit Packaging (UOM), Payments & Promotions**
  - Idempotent checkout (`POST /api/v1/sales`) with server-side totals, tax mode (`exclusive` / `inclusive`), loyalty points earn/redeem, service charge, discount reason logging, and stock locking
  - **Dynamic Multi-Unit Packaging (UOM)** (`/api/v1/inventory/units`): sell and receive in custom packaging units (e.g., `Can ×1`, `Pack ×6`, `Case ×24`) with per-unit pricing, barcodes, and automatic base-unit stock conversion
  - **Practice / Training Mode** (`training_mode: true`): simulated `TRAIN-` receipts without mutating stock or revenue
  - **Cambodia GDT Tax Compliance**: gapless sequential `tax_invoice_number` (`INV-YYYY-OO-000001`) via `invoice_sequences` with `lockForUpdate()`
  - **POS Tile Layout Persistence** (`GET/PUT /api/v1/pos/tile-layout`)
  - Split payments across **Cash**, **KHQR**, **ABA PayWay**, **EMV Card**, and **Gift Cards**
  - P2PE EMV terminal authorization (`POST /api/v1/payments/emv/authorize`)
  - Gift card issuance, lookup, top-up, and redemption (`/api/v1/gift-cards`)
  - Promotion engine supporting coupon codes, percentage/fixed discounts, BOGO, and category/product/event auto-apply (`/api/v1/promotions/evaluate`)
  - Held carts, refunds, and voids with automatic inventory restoration
- **Restaurant / F&B & Kitchen Display System (KDS)**
  - Floor plan tables CRUD, live status (`open`, `occupied`, `waiting_bill`, `cleaning`), and table-to-table transfers (`/api/v1/restaurant/tables`)
  - Menu modifiers (`/api/v1/restaurant/modifiers`) and KDS order firing & status workflow (`pending → preparing → ready → served`) (`/api/v1/kds/orders`)
- **B2B Franchise, Tenant Modules & External Integrations**
  - Tenant plan tiers (`starter`, `pro`, `enterprise`), feature module toggling (`GET/PUT /api/v1/tenant/modules`), and per-outlet franchise royalty consolidation (`GET /api/v1/franchise/royalties`)
  - **ERP & Accounting GL Export** (`POST /api/v1/integrations/erp/export-gl` for QuickBooks, Xero, SAP)
  - **Omnichannel E-Commerce Sync** (`POST /api/v1/integrations/ecommerce/sync` for Shopify & WooCommerce) + sync history (`GET /api/v1/integrations/logs`)
- **Offline-First Synchronization**
  - Delta catalog/inventory/settings sync (`GET /api/v1/inventory/sync`)
  - Batch offline transaction queue reconciliation with duplicate & conflict reporting (`POST /api/v1/sales/sync`)
- **Inventory, Batches & Supply Chain**
  - Multi-outlet stock balances, append-only movement ledger, receiving, adjustments, expiry alerts, and inter-branch stock transfers
  - Batch, lot number, serial number, and expiry date tracking (`/api/v1/inventory/batches`)
  - Purchase orders, suppliers, categories, brands, and bulk spreadsheet imports (`/api/v1/import/{resource}`)
- **Receipts, Thermal Printing & Finance**
  - Dual digital receipt dispatch via **Email & SMS** (`POST /api/v1/sales/{id}/dispatch-receipt`)
  - Raw **ESC/POS** thermal printer command builder & TCP network delivery + cash drawer kick (`POST /api/v1/sales/{id}/print-escpos`)
  - Cash drawer shifts, cash in/out movements, variance calculation with configurable **Cash Variance Alert Threshold**, and Z-Reports (`/api/v1/shifts`)
  - Financial & tax reports, **Staff Reason-Code Analytics** (`GET /api/v1/reports/reason-codes`), operating expenses, **HRM ↔ POS User Linking & Payroll Posting**, customer **Marketing Consent** tracking, dashboard analytics, and gamified **Staff Performance Leaderboard** (`GET /api/v1/reports/leaderboard`)
  - Immutable request & audit logging (`/api/v1/audit-logs`)
- **Dynamic System Settings**
  - Full key-value configuration (`GET/PUT /api/v1/settings`) dynamically enforced across checkout, tax, currency, payments, receipts, shifts, inventory thresholds, PO prefixes, and loyalty rules.

---

## Tech Stack

- **Framework:** Laravel 13 (PHP `^8.2`)
- **Auth:** Laravel Sanctum 4
- **Database:** SQLite (default) or MySQL / PostgreSQL
- **Testing:** PHPUnit 11 (`php artisan test`)

---

## Getting Started

```bash
# 1. Clone the repository
git clone https://github.com/VibolSen/pos-backend.git
cd pos-backend

# 2. Install dependencies & configure environment
composer install
cp .env.example .env
php artisan key:generate

# 3. Create SQLite DB (or configure MySQL in .env), migrate & seed demo data
touch database/database.sqlite
php artisan migrate --seed

# 4. Start the API server (http://127.0.0.1:8000)
php artisan serve
```

### Demo Accounts (Seeded)
| Role | Email | Password |
|---|---|---|
| Super Admin | `superadmin@pos.com` | `password` |
| Outlet Manager | `manager@pos.com` | `password` |
| Supervisor | `supervisor@pos.com` | `password` |
| Cashier | `cashier@pos.com` | `password` |
| Inventory Clerk | `inventory@pos.com` | `password` |
| Accountant | `accountant@pos.com` | `password` |
| Customer | `customer@pos.com` | `password` |

---

## Running Tests

```bash
php artisan test
```

---

## Related Repository

- **Frontend (Next.js 16 + React 19 + Tailwind CSS 4):** [https://github.com/VibolSen/pos-frontend](https://github.com/VibolSen/pos-frontend)
