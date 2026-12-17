=== NVF ERP para WooCommerce ===
Contributors: nvfsolutions
Tags: erp, inventario, stock, facturación, pedidos
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Conecta la tienda con NVF ERP: pedidos, pagos y notas van al ERP; productos, stock, precios y estados vuelven a la tienda.

== Description ==

* **Pedidos al ERP.** Cada pedido nuevo o modificado se envía firmado a NVF ERP, en segundo plano (Action Scheduler): el cliente nunca espera al ERP. Si el ERP no responde, se reintenta durante algo más de un día.
* **Pagos y notas.** El pago aprobado o el reembolso total, y la nota del checkout como mensaje: la respuesta escrita en NVF ERP le llega al cliente como nota del pedido.
* **Catálogo desde el ERP.** Ficha (nombre, descripción, categorías, código de barras, fotos), stock y precio. Crea lo que falta, incluidas las variaciones.
* **Estados.** Facturado, enviado, entregado o cancelado en el ERP quedan en el pedido como nota, con el número de factura y el seguimiento. Entregado completa el pedido; cancelado lo cancela.
* **Seguro.** Cada aviso del ERP se verifica con el secreto del canal (HMAC-SHA256, con hora y versión) y se descartan los repetidos. El secreto se guarda cifrado.
* Compatible con HPOS (tablas de pedidos de WooCommerce).

== Installation ==

1. En NVF ERP, en Pedidos › Canales, conectar un canal «Tienda web propia».
2. Subir el plugin (Plugins › Añadir nuevo › Subir plugin) y activarlo.
3. En WooCommerce › NVF ERP, pegar la dirección del webhook y el secreto del canal, y guardar.
4. Copiar la «Dirección para recibir cambios» en el canal de NVF ERP.
5. «Probar conexión». Para traer los pedidos ya hechos: «Enviar los pedidos de los últimos N días».

== Frequently Asked Questions ==

= ¿Qué pasa si el ERP no está disponible? =
Los pedidos quedan en cola y se reintentan solos (1 min, 5 min, 15 min, 1 h, 3 h, 6 h y 12 h). El registro de WooCommerce › NVF ERP muestra cada envío.

= ¿El ERP puede cambiar algo sin firma? =
No. Sin una firma válida la tienda responde 401 y no toca nada.

= ¿Cómo se une un producto del ERP con uno de la tienda? =
Por el «Id en el canal» de la publicación (el id del producto o de la variación en WooCommerce) y, si no está, por SKU.

= ¿Y los impuestos? =
El plugin no cambia la configuración de impuestos de WooCommerce: el precio que manda el ERP se carga como precio normal.

== Changelog ==

= 0.3.0 =
* Pago Móvil verificado por NVF ERP (Venezuela): el cliente informa teléfono y referencia; el pedido pasa a pagado cuando el banco lo confirma.

= 0.2.0 =
* «Probar conexión» avisa cuando la tienda está conectada al sandbox de integraciones y no a NVF ERP.

= 0.1.0 =
* Primera versión.
