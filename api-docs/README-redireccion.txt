La documentación se despliega con el repo en https://api.caddy.com.ar/api/api-docs/ (producción) y
https://api.caddy.com.ar/sandbox/api-docs/ (sandbox). La dirección histórica https://api.caddy.com.ar/api-docs/
(raíz del dominio, fuera del deploy) tiene que redirigir acá: reemplazar su index.html por

<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="0; url=/api/api-docs/">
<link rel="canonical" href="https://api.caddy.com.ar/api/api-docs/"><a href="/api/api-docs/">Documentación de la API</a>
