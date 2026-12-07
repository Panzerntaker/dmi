# Laravel / PHP REST API Contract (PT Dharma Masagi Indonesia)

Frontend calls `VITE_API_BASE_URL` (e.g. `/api` on the same Laravel domain or `https://api.domain.com/api`).
When `VITE_API_BASE_URL` is empty, the frontend automatically falls back to browser `localStorage` for offline/local preview.

All requests send `Accept: application/json`, `Content-Type: application/json`, and `Authorization: Bearer <token>` (Sanctum / JWT) when signed in.

## Database Schema
Import `database/mysql-schema.sql` into MySQL 8.0+ / MariaDB 10.6+ (or translate tables directly into Laravel migrations).

## Endpoints

### Authentication (`/api/auth/*`)
- `POST /api/auth/register` — body: `{ name, email, password, password_confirmation }` -> `201 { message }`
  - **Tidak** mengembalikan `user` maupun `token`. Respons identik untuk email baru dan
    email yang sudah terdaftar (anti-enumerasi), jadi klien harus memanggil
    `/api/auth/login` setelah mendaftar.
  - Email dari penyedia surat sementara (temp mail) ditolak `422` pada field `email`.
- `POST /api/auth/login` — body: `{ email, password }` -> `{ user, token }`
- `GET /api/auth/me` (auth) -> `{ user }`
- `POST /api/auth/logout` (auth) -> `204`
- `POST /api/auth/forgot-password` — body: `{ email }` -> `{ message }`
- `POST /api/auth/resend-verification` (auth) -> `{ message }`

`user` shape: `{ uid, email, displayName, role: "member" | "admin", emailVerified: boolean }`

### Programs (`/api/programs`)
- `GET /api/programs` (public) -> `Program[]`
- `POST /api/programs` (admin) -> `Program`
- `PUT /api/programs/{id}` (admin) -> `Program`
- `DELETE /api/programs/{id}` (admin) -> `204`

### Registrations (`/api/registrations`)
- `POST /api/registrations` (public or auth) -> `Registration`
- `GET /api/registrations/me` (auth) -> `Registration[]`
- `PATCH /api/registrations/{regCode}/cancel` (auth owner) -> `Registration`
- `GET /api/registrations` (admin) -> `Registration[]`
- `PATCH /api/registrations/{regCode}` (admin) — body: `{ status, adminNote }` -> `Registration`

### Certificates (`/api/certificates`)
- `GET /api/certificates/{certId}` (public verification) -> `Certificate`
- `GET /api/certificates` (admin) -> `Certificate[]`
- `POST /api/certificates` (admin) -> `Certificate`
- `PATCH /api/certificates/{certId}` (admin) — body: `{ status: "active" | "revoked" }` -> `Certificate`

### Inquiries (`/api/inquiries`)
- `POST /api/inquiries` (public contact form) -> `Inquiry`
- `GET /api/inquiries` (admin) -> `Inquiry[]`
- `PATCH /api/inquiries/{id}` (admin) — body: `{ status: "new" | "in_progress" | "resolved" }` -> `Inquiry`

### Admin Access (`/api/admins`)
- `GET /api/admins` (admin) -> `AdminRecord[]`
- `POST /api/admins` (admin) -> `AdminRecord`
- `DELETE /api/admins/{uid}` (admin) -> `204`

### Partners (`/api/partners`)
- `GET /api/partners` (public) -> `PartnerInstitution[]`
- `POST /api/partners` (admin) — body: `{ name, shortCode?, kind?, logoUrl? }` -> `PartnerInstitution`
- `DELETE /api/partners/{id}` (admin) -> `204`
