# NVF ERP para WooCommerce

Plugin de WordPress que conecta una tienda WooCommerce con [NVF ERP](https://nvfsolutions.com) con el protocolo de «Tienda web propia», versión 1. Para el usuario final, ver [readme.txt](readme.txt).

Usa la librería [nvf-erp-store-sdk-php](https://github.com/jnieto01/nvf-erp-store-sdk-php) (MIT), copiada en `lib/store-sdk` con `make sdk`.

## Qué hace

| Sentido | Qué | Cómo |
|---|---|---|
| Tienda → ERP | pedido (alta y cambios) | `woocommerce_new_order`, `woocommerce_update_order`, cambio de estado → tarea del Action Scheduler, una pendiente por pedido |
| Tienda → ERP | pago | pago completo (aprobado) y reembolso total |
| Tienda → ERP | mensaje | la nota del checkout, en la conversación `order-<id>` |
| ERP → tienda | `product` | busca por id de publicación o SKU; crea (simple o variación) si está permitido; huella para no reescribir; fotos en segundo plano, verificadas por SHA-256 |
| ERP → tienda | `stock`, `price` | stock gestionado; precio normal solo si la moneda es la de la tienda |
| ERP → tienda | `order` | nota con número, factura y seguimiento; entregado → completado, cancelado → cancelado |
| ERP → tienda | `message` | nota para el cliente (le llega por correo) |

Lo que cambia el ERP no vuelve al ERP como eco. Los avisos repetidos se descartan con la tabla `nvf_erp_events`.

## Seguridad

- La ruta `POST /wp-json/nvf-erp/v1/push` es pública a propósito: quien llama se identifica con la firma. Sin firma válida, 401 y nada cambia.
- El secreto se guarda cifrado con AES-256-GCM y una clave derivada de las claves de `wp-config.php`. No se muestra nunca.
- Las fotos solo se piden al origen del ERP, solo en su carpeta de medios, y entran si coinciden con su huella.
- La pantalla de ajustes exige `manage_woocommerce` y nonce en cada acción.

## Desarrollo

Todo corre en Docker con imágenes oficiales (`wordpress:php8.3-apache`, `wordpress:cli-php8.3`, `mysql:8.4`):

```sh
make sdk     # copia la librería
make up      # WordPress + WooCommerce en http://localhost:4821 (solo local; contraseñas en dev/.env.local)
make test    # tests dentro de ese WordPress, contra un ERP falso
make lint
make dist    # dist/nvf-erp-woocommerce-<versión>.zip + .sha256
make down    # make clean borra los datos
```

Los tests guardan y restauran la configuración del sitio, así que un canal conectado a mano sigue funcionando después de `make test`.

Para probar contra el ERP local: canal «Tienda web propia» con «Dirección para recibir cambios» `http://127.0.0.1:4821/wp-json/nvf-erp/v1/push`, y en el plugin la dirección del webhook con `host.docker.internal:4810` en lugar de la IP del ERP.

## Licencia

GPL-2.0 o posterior. La librería de `lib/store-sdk` es MIT.
