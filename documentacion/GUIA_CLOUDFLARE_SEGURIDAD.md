# Guía de Seguridad y Preparación del Dominio con Cloudflare

Este documento detalla la configuración aplicada en el código y los ajustes requeridos en el panel de **Cloudflare** delante del despliegue en **Vercel** (`Sistema_escolar`).

---

## 1. Arquitectura de Tráfico

```text
Usuario (HTTPS) ──► Cloudflare Edge (WAF + Bot Fight + SSL Strict) ──► Vercel Serverless (HSTS + CSP + RLS) ──► Neon PostgreSQL (RLS + SSL)
```

---

## 2. Configuración DNS y Dominio en Cloudflare + Vercel

1. **Vercel (`Project Settings > Domains`)**:
   - Agregar el dominio personalizado (ej. `sistema.tudominio.com` o `tudominio.com`).
2. **Cloudflare (`DNS > Records`)**:
   - Para subdominio: `CNAME` apuntando a `cname.vercel-dns.com` con estado **Proxied (Nube Naranja)**.
   - Para dominio raíz (`@`): `A` apuntando a `76.76.21.21` (o CNAME flattening según indique Vercel) con estado **Proxied**.
   - *Nota:* Si Vercel solicita verificar el certificado inicialmente, usar temporalmente *DNS Only*, validar el certificado en Vercel y luego activar **Proxied**.

---

## 3. HTTPS Obligatorio y HSTS (SSL/TLS)

En **Cloudflare Dashboard > SSL/TLS**:
1. **Overview**: seleccionar **Full (Strict)** (cifrado de extremo a extremo con certificado válido en Vercel).
2. **Edge Certificates**:
   - Activar **Always Use HTTPS** (redirección 301 automática de `http://` a `https://`).
   - Activar **Automatic HTTPS Rewrites**.
   - **Minimum TLS Version**: `TLS 1.2` (recomendado `TLS 1.2` o `TLS 1.3`).
   - **HTTP Strict Transport Security (HSTS)**: activar con `Max Age = 12 months (31536000)`, `Include subdomains = ON`, `Preload = ON`, `No-Sniff Header = ON`.
3. En la aplicación, [`app/security.php`](../app/security.php) y [`vercel.json`](../vercel.json) ya emiten `Strict-Transport-Security` y `enforce_https_redirect()` (activable también con `CLOUDFLARE_FORCE_HTTPS=1`).

---

## 4. Reglas WAF y Protección contra Fuerza Bruta

En **Cloudflare Dashboard > Security > WAF**:
1. **Managed Rules**: mantener activo el *Cloudflare Managed Ruleset* y *OWASP Core Ruleset* (en plan Pro+) o reglas equivalentes contra SQLi/XSS.
2. **Rate Limiting Rules** (protección de autenticación):
   - **Regla 1 (Login):** Si `http.request.uri.path` contiene `/login.php` y método `POST`, limitar a **10 peticiones / 1 minuto por IP** -> Acción: `Block` o `Managed Challenge`.
   - **Regla 2 (Recuperación de contraseña):** Si `http.request.uri.path` contiene `/recuperar_password.php` y método `POST`, limitar a **5 peticiones / 1 minuto por IP** -> Acción: `Managed Challenge`.
3. **Custom Rules (Bloqueo de rutas sensibles / bots escáneres)**:
   - Bloquear rutas inexistentes de escaneo (`/wp-admin`, `/wp-login.php`, `/.env`, `/.git`, `/phpmyadmin`).

---

## 5. Protección contra Bots (Bot Fight Mode + Turnstile)

1. **Cloudflare Bots**: activar **Bot Fight Mode** (plan Free) o **Super Bot Fight Mode** (Pro).
2. **Cloudflare Turnstile (integrado en `public/login.php`)**:
   - Crear un widget en **Cloudflare > Turnstile** con el dominio de producción.
   - Configurar en **Vercel > Environment Variables**:
     - `TURNSTILE_SITE_KEY=<clave_publica_del_widget>`
     - `TURNSTILE_SECRET_KEY=<clave_secreta_del_widget>`
   - Al estar presentes, [`public/login.php`](../public/login.php) renderiza el widget automáticamente y [`verify_turnstile_token()`](../app/security.php) valida el token en el servidor contra `https://challenges.cloudflare.com/turnstile/v0/siteverify`.
3. **Rastreadores**: [`public/robots.txt`](../public/robots.txt) y la cabecera `X-Robots-Tag: noindex, nofollow, noarchive` evitan la indexación de paneles internos.

---

## 6. Activación de RLS en Neon PostgreSQL

Ejecutar una sola vez en **Neon SQL Editor** el archivo [`database/rls_seguridad.sql`](../database/rls_seguridad.sql). El runtime PHP ya inyecta `app.current_user_id`, `app.current_user_role` y `app.auth_flow` en cada solicitud desde [`app/bootstrap.php`](../app/bootstrap.php).
