# OpenClockIn — app.openclock.com.mx (producción)

Desplegado el 22-dic-2026 desde `github.com/Ixaya/openclockin`, rama `v1`, commit
**643305361886b5237dee09617e0982c0ca782f31**, más el **parche declarado** de esta rama
(ver «Desviación declarada» al final).

## Qué hay en el stack

| fichero | qué es |
|---|---|
| `compose.yaml` | el stack del parque: red `web`, entrypoint `websecure`, `tls=true`, router `Host(app.openclock.com.mx)`, **sin puertos publicados** |
| `.env` | únicos secretos (0600). Generado en el host; la contraseña de la base no viajó por ningún canal |
| `.admin-pass` | contraseña del admin `admin@openclock.com.mx` (0600). **Rótala** cuando la entregues |
| `repo/` | clon de la rama desplegada — el código que corre. No se edita: se cambia de commit y se reconstruye |
| `e2e.sh` | recorrido de aceptación contra la URL pública |
| `DEPLOY.md` | este documento |

## Cuatro contenedores

`db` (postgres:17-alpine, volumen `openclockin-saas_db-data`), `php` (imagen
`openclockin-php:prod`, 9000), `nginx` (`openclockin-saas-nginx-1`, la única boca, en las
redes `interna` y `web`) y `web` (Nuxt/Nitro, `openclockin-web:prod`).

Topes: db 160m · php 128m · nginx 64m · web 256m. Medido: **~113 MB reales** en total
(host t4g.small de 1858 MB, sin swap, con el demo `openclockin` arriba).

## Operación

```bash
cd /opt/docker/containers/app-openclockin-saas
docker compose ps
docker compose logs -f php            # arranque, migraciones, estado del PSC
docker exec openclockin-saas-php-1 php /app/bin/migrate status
docker exec openclockin-saas-db-1 psql -U openclockin -d openclockin -c '\dt'
```

Actualizar a un commit nuevo: `cd repo && git fetch --depth 1 origin <rama> && git reset --hard
FETCH_HEAD`, y después `docker compose build php web && docker compose up -d`
(si sólo cambió la interfaz, basta `docker compose build web && docker compose up -d web`).

## Estado del producto (lo que NO está configurado, y se dice)

- **Sin PSC**: `OPENCLOCKIN_PSC_URL` vacío. Se ficha y se guarda, pero las marcas quedan «en
  cola de sellado» y **no hay constancia de tiempo válida**. Lo avisa el log del contenedor
  `php` al arrancar. Contratarlo es decisión de quien opera.
- **Sin SMTP**: el aviso por correo no se envía desde aquí.
- **La capa SaaS** (`openclockin-saas`: aprovisionamiento, medición por trabajadores activos,
  paquetes, facturación) **no está desplegada** en este host. Es plano de control/CLI, no
  forma parte de la superficie pública.

## Desviación declarada respecto a `v1` HEAD

**Qué.** La cookie de sesión `oci_sesion` salía **sin `Secure`** cuando el login pasaba por la
interfaz Nuxt (`POST /entrar` → `web` → API PHP). Las rutas que van directas a PHP
(`/admin/*`, `/panel`, `/marcas`, `/salud`…) sí la llevaban.

**Por qué.** `web/server/utils/api-php.ts`, en `pedirPhp()`, construía las cabeceras de la
petición al API sin reenviar `x-forwarded-proto`. El nginx de entrada sí lo pone
(`map $http_x_forwarded_proto $esquema_efectivo`) y el nginx del API lo pasa a PHP como
`HTTP_X_FORWARDED_PROTO`, pero Nuxt lo tiraba; PHP (`src/Http/Request.php`) veía `http` y
`sessionCookie()` omitía `Secure`. La sesión podía viajar por una conexión en claro.

**Fichero y línea.** `web/server/utils/api-php.ts`, dentro de `pedirPhp()`, justo después de
reenviar la cookie (líneas 60-64 de la rama `fix/cookie-secure-entrar`):

```ts
const proto = getHeader(event, 'x-forwarded-proto')
if (proto) cabeceras['x-forwarded-proto'] = proto
```

**Por qué se aplica como parche y no se espera a `v1.1`.** Es un defecto de seguridad en
producción y el arreglo es de una línea, sobre un único fichero, sin tocar rutas, sin tocar el
`302` de `/`, sin tocar el portal. El resto del árbol es idéntico a `v1` HEAD `6433053`.

**Reverso exacto**, en el host:

```bash
cd /opt/docker/containers/app-openclockin-saas/repo
git revert --no-edit a75acff        # el commit del parche en esta rama
docker compose -f ../compose.yaml build web && docker compose -f ../compose.yaml up -d web
# o, para volver a v1 pura y dura:
git fetch --depth 1 origin v1 && git reset --hard FETCH_HEAD
docker compose -f ../compose.yaml build web && docker compose -f ../compose.yaml up -d web
```

## Esquema de la base (14 tablas, 6 migraciones)

`0001 ledger · 0002 append_only · 0003 punch_canonical_occurred_at · 0004 auth ·
0005 idem · 0006 seal_job`. Las aplica el propio producto al arrancar (`deploy/php/bootstrap.php`
→ `Migrator::up()`), en orden y cada una en su transacción; desde base limpia son las seis.
