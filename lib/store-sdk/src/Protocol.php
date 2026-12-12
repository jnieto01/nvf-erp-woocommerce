<?php

declare(strict_types=1);

namespace NvfErp\StoreSdk;

/** Constantes del protocolo de NVF ERP para tiendas web propias (versión 1). */
final class Protocol
{
    public const VERSION = '1';

    public const HEADER_EVENT = 'X-NVF-Event-Id';
    public const HEADER_TIMESTAMP = 'X-NVF-Timestamp';
    public const HEADER_SIGNATURE = 'X-NVF-Signature';
    public const HEADER_VERSION = 'X-NVF-Version';

    /** Segundos de diferencia aceptados entre la hora del aviso y la del que lo recibe. */
    public const MAX_SKEW = 300;

    /** Largo máximo del id de evento que acepta el ERP. */
    public const MAX_EVENT_ID = 160;

    // Tienda → ERP
    public const TYPE_ORDER = 'order';
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_MESSAGE = 'message';
    /** Prueba de conexión: el ERP la acepta y no hace nada. */
    public const TYPE_PING = 'ping';

    /** Lo que devuelve Client::ping(): quién respondió la prueba */
    public const MODE_SANDBOX = 'sandbox';
    public const MODE_ERP = 'erp';

    // ERP → tienda (además de order y message)
    public const TYPE_PRODUCT = 'product';
    public const TYPE_STOCK = 'stock';
    public const TYPE_PRICE = 'price';

    /** Estados de un pedido. */
    public const ORDER_STATUSES = ['received', 'accepted', 'invoiced', 'shipped', 'delivered', 'cancelled', 'returned'];

    /** Estado del cobro de un pedido. */
    public const ORDER_PAYMENTS = ['pending', 'paid', 'refunded'];

    /** Estados de un pago. */
    public const PAYMENT_STATUSES = ['approved', 'pending', 'refunded', 'rejected'];

    private function __construct()
    {
    }
}
