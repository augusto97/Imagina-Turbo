# Imagina Turbo: paquetes de distribución

Esta rama es **huérfana**: no comparte historial con `main` y solo guarda los ZIPs listos para instalar en WordPress. El código fuente está en `main`.

## Versiones

| Versión | ZIP | Generado desde `main` | Fecha |
|---|---|---|---|
| 0.35.0 | [`imagina-turbo-0.35.0.zip`](imagina-turbo-0.35.0.zip) | `71cefb5` | 2026-12-17 |
| 0.34.0 | [`imagina-turbo-0.34.0.zip`](imagina-turbo-0.34.0.zip) | `7b172f7` | 2026-12-17 |
| 0.33.0 | [`imagina-turbo-0.33.0.zip`](imagina-turbo-0.33.0.zip) | `24ace26` | 2026-12-17 |
| 0.32.0 | [`imagina-turbo-0.32.0.zip`](imagina-turbo-0.32.0.zip) | `5c6ca61` | 2026-12-17 |
| 0.31.0 | [`imagina-turbo-0.31.0.zip`](imagina-turbo-0.31.0.zip) | `0164ea8` | 2026-12-17 |
| 0.30.0 | [`imagina-turbo-0.30.0.zip`](imagina-turbo-0.30.0.zip) | `a22a3ec` | 2026-12-17 |
| 0.29.0 | [`imagina-turbo-0.29.0.zip`](imagina-turbo-0.29.0.zip) | `8f0141b` | 2026-12-16 |
| 0.28.0 | [`imagina-turbo-0.28.0.zip`](imagina-turbo-0.28.0.zip) | `4890ba3` | 2026-12-16 |
| 0.27.0 | [`imagina-turbo-0.27.0.zip`](imagina-turbo-0.27.0.zip) | `68b8b5a` | 2026-12-04 |
| 0.26.0 | [`imagina-turbo-0.26.0.zip`](imagina-turbo-0.26.0.zip) | `9aaa38f` | 2026-12-02 |
| 0.25.6 | [`imagina-turbo-0.25.6.zip`](imagina-turbo-0.25.6.zip) | `d57c0b4` | 2026-11-19 |
| 0.25.5 | [`imagina-turbo-0.25.5.zip`](imagina-turbo-0.25.5.zip) | `8ce30db` | 2026-11-18 |
| 0.25.4 | [`imagina-turbo-0.25.4.zip`](imagina-turbo-0.25.4.zip) | `c144c1a` | 2026-11-18 |
| 0.25.3 | [`imagina-turbo-0.25.3.zip`](imagina-turbo-0.25.3.zip) | `e3ea3c2` | 2026-11-18 |
| 0.25.2 | [`imagina-turbo-0.25.2.zip`](imagina-turbo-0.25.2.zip) | `b3c7725` | 2026-11-18 |
| 0.25.1 | [`imagina-turbo-0.25.1.zip`](imagina-turbo-0.25.1.zip) | `79e6ffd` | 2026-11-18 |
| 0.25.0 | [`imagina-turbo-0.25.0.zip`](imagina-turbo-0.25.0.zip) | `4031660` | 2026-11-17 |
| 0.24.0 | [`imagina-turbo-0.24.0.zip`](imagina-turbo-0.24.0.zip) | `1db139d` | 2026-11-17 |
| 0.23.0 | [`imagina-turbo-0.23.0.zip`](imagina-turbo-0.23.0.zip) | `b1a1f59` | 2026-11-17 |
| 0.22.1 | [`imagina-turbo-0.22.1.zip`](imagina-turbo-0.22.1.zip) | `040ce29` | 2026-11-02 |

Las versiones anteriores a la 0.22.1 no están aquí: se entregaron como archivo en su momento.

## Cómo se genera cada ZIP

Desde el commit de `main` de esa versión:

```bash
bin/build.sh <directorio_de_salida>
```

El script compila el admin (`npm ci` + Vite), minifica los scripts del frontend, instala las dependencias de producción con `classmap-authoritative`, quita lo que no se ejecuta (repositorios git, pruebas, documentación de las dependencias) y comprueba la sintaxis PHP.

## Comprobar un ZIP

```bash
sha256sum -c SHA256SUMS
```

## Convención

- Un ZIP por versión, con el nombre `imagina-turbo-<versión>.zip`. Un ZIP publicado no se reemplaza: una corrección es una versión nueva.
- Cada versión añade su fila a la tabla y su línea a `SHA256SUMS`, en un commit propio.
- La licencia la inyecta Imagina Updater al subir el ZIP; estos paquetes son los que se suben ahí.
