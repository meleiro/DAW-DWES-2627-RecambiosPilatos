<?php
declare(strict_types=1);

/**
 * Consultas de informe: agrupaciones y cálculos que realiza PostgreSQL.
 *
 * Las vistas solo muestran las filas devueltas; no hacen SUM en PHP.
 */
final class InformeRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** EJ11 · Unidades e importes de pedidos por categoría. */
    public function ventas(): array
    {
        // EJ11:INICIO

        // TODO EJ11.1: Partir de categorias para conservar las que no venden.
        // TODO EJ11.2: Usar LEFT JOIN con productos y lineas_pedido.
        // TODO EJ11.3: Excluir pedidos cancelados sin perder filas vacías.
        // TODO EJ11.4: Calcular SUM, GROUP BY y COALESCE.
        // La vista espera: id, nombre, unidades e importe.

            $sql = "
                    SELECT c.id,
                c.nombre,
                
                COALESCE( 
                    SUM(l.cantidad)
                    FILTER (WHERE pe.estado <> 'cancelado')
                    , 0
                ) AS unidades,
                
                COALESCE(
                    SUM(l.precio_unitario * l.cantidad)
                    FILTER (WHERE pe.estado <> 'cancelado'),
                    0
                ) AS importe
                
            FROM categorias c
            LEFT JOIN productos p
            ON p.categoria_id = c.id
            LEFT JOIN lineas_pedido l
            ON l.producto_id = p.id
            LEFT JOIN pedidos pe
                ON pe.id = l.pedido_id
            GROUP BY c.id, c.nombre
            ORDER BY c.nombre;
        ";

        $consulta = $this->pdo->query($sql);

        return $consulta->fetchAll();
        
        // EJ11:FIN
    }
}
