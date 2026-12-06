# POS System Management — Backend API (`pos-backend`)

RESTful backend API for a full-stack **Point of Sale (POS) & Retail Back-Office Management System** built with **Laravel 13**, **PHP 8.2+**, and **Laravel Sanctum 4**, localized for Cambodia (**USD / KHR** dual currency, **KHQR**, **ABA PayWay**, **EMV Card**, **Gift Cards**, and **English / Khmer** settings).

> **Frontend Companion Repository:** [VibolSen/pos-frontend](https://github.com/VibolSen/pos-frontend)

---

## Key Features

- **Authentication & Fast Terminal Access**
  - Token-based authentication via Laravel Sanctum (`POST /api/v1/auth/login`, `/me`, `/auth/logout`)
  - Fast cashier PIN login & switch (`POST /api/v1/auth/pin-login`) and supervisor PIN override (`POST /api/v1/auth/verify-pin`)
  - Biometric / Passkey terminal enrollment & unlock (`GET/POST /api/v1/auth/biometrics`, `POST /api/v1/auth/biometric-login`)
- **Dynamic RBAC (8 Roles, 19 Capabilities)**
  - Roles: `super_admin`, `admin`, `outlet_manager`, `supervisor`, `cashier`, `inventory_clerk`, `accountant`, `customer`
  - Editable permission matrix persisted in the `roles` table (`GET/PUT /api/v1/roles/permissions/{role}`)
- **POS Checkout, Payments & Promotions**
  - Idempotent checkout (`POST /api/v1/sales`) with server-side totals, tax mode (`exclusive` / `inclusive`), loyalty points earn/redeem, and stock locking
  - Split payments across **Cash**, **KHQR**, **ABA PayWay**, **EMV Card**, and **Gift Cards**
  - P2PE EMV terminal authorization (`POST /api/v1/payments/emv/authorize`)
  - Gift card issuance, lookup, top-up, and redemption (`/api/v1/gift-cards`)
  - Promotion engine supporting coupon codes, percentage/fixed discounts, BOGO, and category/product/event auto-apply (`/api/v1/promotions/evaluate`)
  - Held carts, refunds, and voids with automatic inventory restoration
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
  - Cash drawer shifts, cash in/out movements, variance calculation, and Z-Reports (`/api/v1/shifts`)
  - Financial & tax reports, operating expenses, dashboard analytics, and gamified **Staff Performance Leaderboard** (`GET /api/v1/reports/leaderboard`)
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
