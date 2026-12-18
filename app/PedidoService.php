<?php
declare(strict_types=1);

/**
 * Reglas de negocio de los pedidos.
 *
 * A diferencia de un repositorio sencillo, aquí coordinamos varias tablas.
 * Por eso la creación y la cancelación necesitan transacciones.
 */
final class PedidoService
{
    // Estados reconocidos por la restricción CHECK de PostgreSQL.
    public const ESTADOS = [
        'pendiente',
        'preparando',
        'enviado',
        'entregado',
        'cancelado',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** Consultar los pedidos y el nombre del cliente, de diez en diez. */
    public function listar(int $pagina): array
    {
        $total = (int) $this->pdo
            ->query('SELECT COUNT(*) FROM pedidos')
            ->fetchColumn();

        $paginas = max(1, (int) ceil($total / 10));
        $pagina = min($pagina, $paginas);

        // JOIN recupera el nombre del cliente asociado a cada pedido.
        $st = $this->pdo->prepare(
            'SELECT p.id, p.fecha, p.estado, p.total,
                    c.nombre, c.apellidos
             FROM pedidos p
             JOIN clientes c ON c.id = p.cliente_id
             ORDER BY p.id DESC
             LIMIT 10 OFFSET :off'
        );
        $st->bindValue(':off', ($pagina - 1) * 10, PDO::PARAM_INT);
        $st->execute();

        return [
            'filas' => $st->fetchAll(),
            'pagina' => $pagina,
            'paginas' => $paginas,
            'total' => $total,
        ];
    }

    /** Recuperar la cabecera del pedido y, después, sus líneas. */
    public function detalle(int $id): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT p.id, p.fecha, p.estado, p.total,
                    c.nombre, c.apellidos, c.email
             FROM pedidos p
             JOIN clientes c ON c.id = p.cliente_id
             WHERE p.id = :id'
        );
        $st->execute(['id' => $id]);
        $pedido = $st->fetch();

        if (!$pedido) {
            return null;
        }

        // El precio_unitario se guarda en la línea: no cambia si cambia
        // el precio actual del producto en el catálogo.
        $st = $this->pdo->prepare(
            'SELECT l.producto_id, l.cantidad, l.precio_unitario,
                    l.cantidad * l.precio_unitario AS subtotal,
                    p.nombre, p.referencia
             FROM lineas_pedido l
             JOIN productos p ON p.id = l.producto_id
             WHERE l.pedido_id = :id
             ORDER BY l.id'
        );
        $st->execute(['id' => $id]);
        $pedido['lineas'] = $st->fetchAll();

        return $pedido;
    }

    /**
     * EJ09 · Crear un pedido completo de forma atómica.
     * Si falla una línea, no debe quedar cabecera ni stock descontado.
     */
    public function crear(int $cliente, array $lineas): int
    {
        // EJ09:INICIO

        // TODO EJ09.1 — Validar y agrupar las líneas antes de abrir la transacción.
        // - Revisa case 'pedido_form' de public/index.php: cada línea contiene
        //   producto_id y cantidad. El cliente llega como identificador.
        // - Comprueba que hay entre 1 y 5 líneas y que cada una es un array.
        // - Usa entero() para validar IDs positivos y cantidades de 1 a 1000.
        // - Crea un array asociativo cuya clave sea el ID del producto y cuyo
        //   valor sea la suma de las cantidades solicitadas para ese producto.
        // - Rechaza una cantidad acumulada superior a 1000 por producto.
        // - Ordena los IDs numéricamente con ksort() para bloquear las filas
        //   siempre en el mismo orden y reducir el riesgo de interbloqueos.
        // - Si un dato no es válido, lanza ErrorValidacion con su motivo.

        // TODO EJ09.2 — Abrir una transacción.
        // - Utiliza beginTransaction() y un bloque try/catch que abarque
        //   todas las operaciones de escritura y la confirmación final.
        // - Si alguna línea falla, no debe quedar ninguna parte del pedido.

        // TODO EJ09.3 — Insertar la cabecera.
        // - Consulta la tabla pedidos del script SQL: cliente_id es obligatorio;
        //   fecha, estado pendiente y total inicial tienen valores por defecto.
        // - Prepara un INSERT con marcador para cliente_id y RETURNING id.
        // - Ejecuta y recupera el ID con fetchColumn(); comprueba que existe.
        // - Conserva ese ID para relacionar todas las líneas con la cabecera.

        // TODO EJ09.4 — Preparar las consultas de productos y líneas.
        // - Antes del bucle, prepara un SELECT por ID que recupere precio,
        //   stock y activo. Añade FOR UPDATE para bloquear el producto.
        // - Prepara también un UPDATE de stock y un INSERT de lineas_pedido.
        // - Reutiliza las tres sentencias preparadas en cada iteración.
        // - Recorre el array agrupado. Ejecuta el SELECT y usa fetch().
        // - Rechaza productos inexistentes, inactivos (usa booleano()) o
        //   con existencias insuficientes. Cierra el cursor si es necesario.

        // TODO EJ09.5 — Descontar existencias de forma segura.
        // - Resta la cantidad solicitada al stock del producto identificado.
        // - Añade a WHERE la condición de stock suficiente y producto activo.
        // - Usa marcadores distintos para valores repetidos en PDO nativo.
        // - Comprueba que rowCount() devuelve 1; si no, aborta el pedido.

        // TODO EJ09.6 — Guardar las líneas y calcular el total.
        // - Cada línea requiere pedido_id, producto_id, cantidad y
        //   precio_unitario. Usa el precio leído de PostgreSQL, no de $_POST.
        // - Inicializa un acumulador de céntimos antes del bucle.
        // - Usa centimos() para convertir el precio y multiplica por cantidad.
        // - Suma al acumulador sin utilizar float; respeta NUMERIC(12,2)
        //   (máximo 9999999999.99 euros) para el total del pedido.
        // - Tras el bucle, usa decimal() y actualiza total de la cabecera
        //   con una sentencia preparada que incluya WHERE id = :id.

        // TODO EJ09.7 — Confirmar o deshacer todas las operaciones.
        // - Si todo es correcto, commit() y devuelve el ID como entero.
        // - En catch (Throwable), comprueba inTransaction(), ejecuta
        //   rollBack() si procede y relanza la excepción original.
        // - No confirmes cada línea por separado: el pedido es atómico.

        // PRUEBAS (base de pruebas):
        // 1. Pedido con dos productos válidos: total, líneas y stock correctos.
        // 2. Mismo producto repetido: una línea con la cantidad acumulada.
        // 3. Segunda línea sin stock: no queda cabecera, línea ni descuento.
        // 4. Producto inactivo o ID inexistente: rechazo sin cambios.
        // Retira la excepción Pendiente cuando implementes todos los pasos.

        

        $cliente = entero($cliente);

        if (!$lineas || count($lineas) > 5){
            throw new ErrorValidacion(['lineas'=>'El pedido tiene que tener entre 1 y 5 líneas']);
        }

        $agrupadas=[];

        foreach ($lineas as $linea){
            if(!is_array($linea)){
                throw new ErrorValidacion(['lineas'=>'Fomato de línea no válido']);
            }
            $producto = entero($linea['producto_id'] ?? '');
            $cantidad = entero($linea['cantidad'] ?? '', 1 ,1000);
            $agrupadas[$producto] = ($agrupadas[$producto] ?? 0) + $cantidad;
            if ($agrupadas[$producto] > 1000){
                throw new ErrorValidacion(['cantidad'=>'Máximo 1000 unidades']);
            }
        }

        ksort($agrupadas, SORT_NUMERIC);

        $this->pdo->beginTransaction();

        try{

            $cabecera = $this->pdo->prepare(
                'INSERT INTO pedidos (cliente_id) VALUES (:cliente) RETURNING id'
            );

            $cabecera->execute(['cliente' => $cliente]);
            
            $idGuardado = $cabecera->fetchColumn();

            if ($idGuardado === false){
                throw new RuntimeException('No se pudo recuperar el ID');
            }

            $id = (int) $idGuardado;

            $leer = $this->pdo->prepare(
                'SELECT precio, stock, activo
                FROM 
                productos
                WHERE id = :id
                FOR UPDATE'
            );

            $descontar = $this->pdo->prepare(
                'UPDATE productos
                SET stock = stock - :cantidad
                WHERE id = :id
                    AND stock >= :minimo
                    AND activo = TRUE'
            );

            $insertar = $this->pdo->prepare(
                'INSERT INTO lineas_pedido(
                  pedido_id,
                  producto_id,
                  cantidad,
                  precio_unitario
                ) VALUES (
                  :pedido,
                  :producto,
                  :cantidad,
                  :precio  
                )'
            );

            $total = 0;

            foreach ($agrupadas as $producto => $cantidad){
                $leer->execute([
                    'id' => $producto
                ]);


                $fila = $leer->fetch();

                $leer->closeCursor();

                if ($fila === false || !booleano($fila['activo'])){
                    throw new ErrorValidacion([
                        'producto' => "Producto $producto inexistente o inactivo"
                    ]);
                }

                if ((int) $fila['stock'] < $cantidad){
                    throw new ErrorValidacion([
                        'stock' => "Stock insuficiente"
                    ]);
                }

                $descontar->execute([
                    'cantidad' => $cantidad,
                    'id' => $producto,
                    'minimo' => $cantidad
                ]);

                if ($descontar->rowCount() !== 1){
                    throw new ErrorValidacion([
                        'stock' =>
                          "Stock insuficiente del producto $producto"
                    ]);
                }

                $precio = $fila['precio'];

                $insertar->execute([
                    'pedido' => $id,
                    'producto' => $producto,
                    'cantidad' => $cantidad,
                    'precio' => $precio
                ]);

                $total += centimos($precio) * $cantidad;

                if ($total > 999999999999) {
                    throw new ErrorValidacion ([
                        'total' => 'El importe supera límete'
                    ]);
                }


            }

        $actualizar = $this->pdo->prepare('
                 UPDATE pedidos
                 SET total = :total
                 WHERE id = :id');

        $actualizar->execute([
            'total' => decimal($total),
            'id' => $id
        ]);

        $this->pdo->commit();

        return $id;




        } catch (Throwable $e){
            if($this->pdo->inTransaction()){
                $this->pdo->rollBack();
            }
            // Relanzamos la excepción original para que
            // el controlador pueda informar al usuario.
              throw $e;
        }

        // EJ09:FIN
    }

    /**
     * EJ10 · Cambiar el estado de un pedido.
     * Al cancelar, se devuelve el stock exactamente una vez.
     */
    public function cambiarEstado(int $id, string $nuevo): void
    {
        // EJ10:INICIO

        // TODO EJ10.1 — Abrir la transacción y leer el estado actual.
        // - Valida que el ID sea positivo y el nuevo estado pertenezca a ESTADOS.
        // - Inicia beginTransaction() y protege las operaciones con try/catch.
        // - Prepara un SELECT de estado por ID con FOR UPDATE.
        // - Usa fetchColumn(); si devuelve false, lanza ErrorHttp 404.
        // - El bloqueo impide que dos peticiones cancelen a la vez el pedido.

        // TODO EJ10.2 — Definir las transiciones permitidas.
        // - Construye un array asociativo de estado actual a destinos válidos:
        //   pendiente  -> preparando, cancelado
        //   preparando -> enviado, cancelado
        //   enviado    -> entregado
        //   entregado y cancelado -> ninguno.
        // - Comprueba la transición con in_array() en modo estricto.
        // - Lanza ErrorValidacion si no está permitida, incluso si se repite
        //   el mismo estado. No se cancela un pedido enviado o entregado.

        // TODO EJ10.3 — Reponer existencias si el destino es cancelado.
        // - Solo entra en este paso después de validar la transición.
        // - Recupera las líneas de ese pedido, agrupadas por producto_id,
        //   sumando cantidad y ordenando por producto_id.
        // - Prepara un UPDATE que incremente stock por la cantidad recuperada.
        // - Reutiliza la sentencia para cada producto; comprueba rowCount().
        // - Repón también productos dados de baja: el histórico se conserva.
        // - No borres líneas ni cambies su precio histórico o el total.

        // TODO EJ10.4 — Actualizar el estado y confirmar.
        // - Prepara UPDATE pedidos SET estado ... con WHERE por ID.
        // - Enlaza el nuevo estado y el identificador, ejecuta y confirma.
        // - La firma es void: no devuelvas el ID ni un booleano.

        // TODO EJ10.5 — Gestionar cualquier fallo.
        // - Captura Throwable, comprueba inTransaction(), ejecuta rollBack()
        //   y relanza el error. La reposición y el estado son indivisibles.

        // PRUEBAS (base de pruebas):
        // 1. Pendiente -> preparando -> enviado -> entregado.
        // 2. Cancelar un pendiente: recuperar exactamente su stock.
        // 3. Repetir la cancelación: error y ninguna reposición adicional.
        // 4. Intentar cancelar un enviado: error y stock sin cambios.
        // Retira Pendiente cuando todos los pasos estén implementados.

         $id = entero($id);

         if ( !in_array($nuevo, self::ESTADOS, true)){
             throw new ErrorValidacion([
                'estado' => 'Elestado no es válido'
             ]
             );   
         }

         $this->pdo->beginTransaction();

         try{

            $consulta = $this->pdo->prepare(
                'SELECT estado
                FROM pedidos
                WHERE id = :id
                FOR UPDATE'
            );

            $consulta->execute([
                'id'=> $id
            ]);

            $actual = $consulta->fetchColumn();

            $consulta->closeCursor();

            if ($actual === false){
                throw new ErrorHttp(
                    404,
                    'Pedido inexistente'
                );
            }

            $siguientes = [
                'pendiente' => ['preparando', 'cancelado'],
                'preparando' => ['enviado', 'cancelado'],
                'enviado' => ['entregado'],
                'entregado' => [],
                'cancelado' => [],
                 ];

            $permitidos = $siguientes[$actual] ?? [];

            if (!in_array($nuevo, $permitidos, true)){

                throw new ErrorValidacion([
                    'estado' => ' nos se pasar a este estado'
                ]);

            }

            if ( $nuevo === 'cancelado'){

               $lineas = $this->pdo->prepare(
                    'SELECT producto_id, SUM(cantidad) AS cantidad
                    FROM lineas_pedido
                    WHERE pedido_id = :id
                    GROUP BY producto_id
                    ORDER BY producto_id'
               );

               $lineas ->execute([
                'id' => $id
               ]);

               $filas = $lineas->fetchAll();

               $reponer = $this->pdo->prepare(
                'UPDATE productos
                SET stock = stock + :cantidad
                WHERE id = :id'
               );

               foreach($filas as $fila){
                   $reponer->execute([
                        'cantidad' => (int) $fila['cantidad'], 
                        'id' => (int) $fila['producto_id'], 

                   ]);

                   if ($reponer->rowCount() !== 1){
                    throw new RuntimeException(' No se pudieron reponer existencias');
                   }
               }


            }

            $actualizar = $this->pdo->prepare(
                  'UPDATE pedidos
                  SET estado = :estado
                  WHERE id = :id'
            );

            $actualizar->execute(
                [
                    'id' => $id,
                    'estado' => $nuevo
                    
                ]
            );    
            $this->pdo->commit();
         } catch (Throwable $e){
            if ($this->pdo->inTransaction()){
                $this->pdo->rollBack();
            }

            throw $e;
         }





        // EJ10:FIN
    }
}
