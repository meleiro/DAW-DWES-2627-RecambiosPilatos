<?php
declare(strict_types=1);

/**
 * Capa de acceso a datos de productos.
 * El controlador valida la petición; este repositorio se encarga del SQL.
 * EJ02–EJ06: filtros, listado, búsqueda, alta, edición y borrado.
 */
final class ProductoRepository
{
    // Inyección de dependencias: recibimos la conexión, no la creamos aquí.
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * EJ02 · Crear filtros SQL reutilizables por el COUNT y el SELECT.
     * @param array $f Filtros previamente validados.
     * @return array Fragmento WHERE y parámetros asociados.
     */
    public function condiciones(array $f): array
    {
        // EJ02:INICIO

        // Separamos las expresiones SQL de los valores del usuario.
        $condiciones = [];
        $parametros = [];

        // 1. Búsqueda por nombre o referencia.
        // Una cadena vacía significa que no se aplica este filtro.
        if ($f['q'] !== '') {
            // En ILIKE, % y _ son comodines. Usamos ! como escape.
            // También escapamos el propio ! para buscarlo literalmente.
            $texto = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $f['q']
            );

            // Los % exteriores permiten buscar el texto en cualquier posición.
            $patron = '%' . $texto . '%';

            // ILIKE no distingue mayúsculas de minúsculas en PostgreSQL.
            // Los paréntesis mantienen unido el OR al combinarlo con AND.
            // Cada marcador tiene un nombre distinto para PDO nativo.
            $condiciones[] =
                "(p.nombre ILIKE :q_nombre ESCAPE '!'
             OR p.referencia ILIKE :q_referencia ESCAPE '!') ";

            $parametros['q_nombre'] = $patron;
            $parametros['q_referencia'] = $patron;
        }

        // 2. Categoría: comparar el identificador de la clave foránea.
        if ($f['categoria'] !== '') {
            $condiciones[] = "p.categoria_id = :categoria ";
            $parametros['categoria'] = $f['categoria'];
        }

        // 3. Precio máximo y mínimo: los límites son inclusivos.
        // El precio ya está normalizado como cadena decimal por la validación.
        if ($f['max'] !== '') {
            $condiciones[] = 'p.precio <= :max';
            $parametros['max'] = $f['max'];
        }

        if ($f['min'] !== '') {
            $condiciones[] = 'p.precio >= :min';
            $parametros['min'] = $f['min'];
        }

        // 4. Estado: '' significa todos, '1' activos y '0' inactivos.
        // La comparación estricta permite distinguir '0' de la cadena vacía.
        if ($f['activo'] !== '') {
            $condiciones[] = 'p.activo = :activo';
            // PostgreSQL recibe un valor booleano textual inequívoco.
            $parametros['activo'] = $f['activo'] === '1' ? 'true' : 'false';
        }

        // 5. Unir las condiciones con AND. Sin filtros, no hay WHERE.
        $where = $condiciones ? 'WHERE ' . implode(' AND ', $condiciones) : '';

        // listar() reutiliza ambos elementos para contar y recuperar productos.
        // EJ02:FIN
        return [$where, $parametros];
    }

    /**
     * EJ03 · Listar productos con JOIN, orden y paginación.
     * La vista espera: filas, total, pagina y paginas.
     */
    public function listar(array $f, int $tam = 5): array
    {
        // EJ03:INICIO

        // Evitar tamaños de página inválidos y divisiones por cero.
        if ($tam < 1) {
            throw new InvalidArgumentException(
                'El tamaño de página debe ser positivo.'
            );
        }

        // 1. Desestructurar el array devuelto por condiciones().
        [$where, $parametros] = $this->condiciones($f);

        // 2. Contar todas las coincidencias, antes de aplicar LIMIT y OFFSET.
        $st = $this->pdo->prepare(
            'SELECT COUNT(*) FROM productos p ' . $where
        );
        $st->execute($parametros);
        // fetchColumn() recupera la primera columna de la primera fila.
        $total = (int) $st->fetchColumn();

        // 3. Calcular la paginación. ceil redondea hacia arriba.
        // Incluso sin resultados, la vista muestra página 1 de 1.
        $paginas = max(1, (int) ceil($total / $tam));
        // Limitar la página solicitada al intervalo válido.
        $pagina = max(1, min($f['pagina'], $paginas));
        // Ejemplo: página 2, tamaño 5 -> saltar 5 registros.
        $offset = ($pagina - 1) * $tam;

        // 4. Lista blanca de columnas: los identificadores SQL no se pueden
        // enlazar como valores PDO. Nunca interpolamos directamente $_GET.
        $columnas = [
            'nombre' => 'p.nombre',
            'precio' => 'p.precio',
            'stock' => 'p.stock',
            'referencia' => 'p.referencia'
        ];

        // ?? aplica el orden por nombre si la opción no existe en la lista.
        $col = $columnas[$f['orden']] ?? 'p.nombre';
        // Solo se permite una de estas dos direcciones SQL.
        $dir = $f['dir'] === 'desc' ? 'DESC' : 'ASC';

        // 5. Recuperar la página. JOIN obtiene el nombre de la categoría.
        // AS categoria evita confundirlo con el nombre del producto.
        // El mismo WHERE garantiza que el recuento y la lista coincidan.
        // p.id ASC desempata productos con el mismo valor de ordenación.
        // LIMIT indica cuántas filas devolver; OFFSET, cuántas saltar.
        $st = $this->pdo->prepare(
            "SELECT p.id, p.referencia, p.nombre, p.precio, p.stock,
          p.activo, c.nombre AS categoria
         FROM productos p
         JOIN categorias c ON c.id = p.categoria_id 
         $where
         ORDER BY $col $dir, p.id ASC   
         LIMIT :lim OFFSET :off        
        "
        );

        // 6. Asociar cada valor a su marcador, sin concatenar datos en SQL.
        foreach ($parametros as $k => $v) {
            // is_int distingue enteros de cadenas (incluidos los decimales).
            $tipo = is_int($v)
                ? PDO::PARAM_INT
                : PDO::PARAM_STR;
            // bindValue enlaza el valor actual con el tipo indicado.
            $st->bindValue(":$k", $v, $tipo);
        }

        // 7. LIMIT y OFFSET se enlazan expresamente como enteros.
        $st->bindValue(":lim", $tam, PDO::PARAM_INT);
        $st->bindValue(":off", $offset, PDO::PARAM_INT);

        // 8. Ejecutar con los parámetros ya enlazados.
        $st->execute();

        // 9. fetchAll devuelve las filas de esta página, no todo el catálogo.
        // El controlador pasa este array a productos.php y paginacion.php.
        // EJ03:FIN
        return [
            'filas' => $st->fetchAll(),
            'total' => $total,
            'pagina' => $pagina,
            'paginas' => $paginas,
        ];
    }

    /** EJ04 · Recuperar un producto por su identificador o devolver null. */
    public function buscar(int $id): ?array
    {
        // EJ04:INICIO
        // Seleccionamos los campos que necesitan el detalle y el formulario.
        // categoria_id permite preseleccionar la categoría al editar.
        $sql = "
            SELECT
              id,
              referencia,
              nombre,
              descripcion,
              precio,
              stock,
              categoria_id,
              activo
            FROM productos
        WHERE id = :id
        ";

        // Preparar la consulta y enlazar la clave primaria como entero.
        $st = $this->pdo->prepare($sql);
        $st->bindValue(':id', $id, PDO::PARAM_INT);
        $st->execute();

        // fetch() devuelve una fila asociativa o false si no existe.
        $producto = $st->fetch();

        // El contrato ?array permite array o null, pero no false.
        // El controlador transforma null en un error HTTP 404.
        // EJ04:FIN
        return $producto === false ? null : $producto;
    }

    /**
     * EJ05 · Crear o actualizar un producto.
     * @param int|null $id null indica alta; un ID indica edición.
     * @param array $d Datos ya validados por validarProducto().
     * @return int ID del producto insertado o actualizado.
     */
    public function guardar(?int $id, array $d): int
    {
        // EJ05:INICIO
        // 1. Los nombres de las claves coinciden con los marcadores SQL.
        // No incluimos el ID todavía: solo se necesita en UPDATE.
        $parametros = [
            'referencia' => $d['referencia'],
            'nombre' => $d['nombre'],
            'descripcion' => $d['descripcion'],
            'precio' => $d['precio'],
            'stock' => $d['stock'],
            'categoria_id' => $d['categoria_id'],
            // Convertir el booleano PHP en texto reconocido por PostgreSQL.
            'activo' => $d['activo'] ? 'true' : 'false',
        ];

        // 2. Sin ID, INSERT: PostgreSQL genera la clave primaria.
        if ($id === null) {
            $sql = "
                INSERT INTO productos (
                   referencia,
                   nombre,
                   descripcion,
                   precio,
                   stock,
                   categoria_id,
                   activo
                   )
                   VALUES (
                      :referencia,
                      :nombre,
                      :descripcion,
                      :precio,
                      :stock,
                      :categoria_id,
                      :activo                      
                 )
                 RETURNING id


            ";
        } else {
            // 3. Con ID, UPDATE: WHERE evita modificar todos los productos.
            // RETURNING id recupera el identificador de la fila modificada.
            $sql = "UPDATE productos SET
                     referencia = :referencia,
                     nombre = :nombre,
                     descripcion = :descripcion,
                     precio = :precio,
                     stock = :stock,
                     categoria_id = :categoria_id,
                     activo = :activo
                     WHERE id = :id
                     RETURNING id";

            // El marcador :id solo aparece en la consulta de modificación.
            $parametros['id'] = $id;
        }

        // 4. Preparar y ejecutar con los valores validados.
        // Las restricciones UNIQUE, CHECK y FK siguen aplicándose en la BD.
        $st = $this->pdo->prepare($sql);
        $st->execute($parametros);

        // 5. RETURNING id produce una fila; fetchColumn recupera su ID.
        $idGuardado = $st->fetchColumn();

        // Si el UPDATE no encuentra el producto, no devuelve ninguna fila.
        if ($idGuardado === false) {
            throw new ErrorHttp(
                404,
                'Producto inexistente.'
            );
        }

        // 6. El controlador utiliza este ID para redirigir a la ficha.
        // EJ05:FIN
        return (int) $idGuardado;
    }

    /**
     * EJ06 · Borrado lógico o físico.
     * Baja lógica: activo = FALSE. Borrado físico: DELETE FROM productos.
     */
    public function borrar(int $id, bool $logico): bool
    {
        // EJ06:INICIO
        // 1. Elegir entre dos sentencias fijas según la opción validada.
        // La baja lógica conserva el producto y su histórico de pedidos.
        // El borrado físico puede fallar si existen líneas que lo referencian.
        $sql = $logico
            ? 'UPDATE productos SET activo= FALSE WHERE id = :id'
            : 'DELETE FROM productos WHERE id = :id';

        // 2. Enlazar la clave primaria y ejecutar la operación.
        $st = $this->pdo->prepare($sql);
        $st->bindValue(':id', $id, PDO::PARAM_INT);
        $st->execute();

        // 3. La clave primaria identifica como máximo una fila.
        // rowCount() devuelve las filas afectadas; cero indica ID inexistente.
        // No capturamos errores de integridad como si fueran un éxito.
        // EJ06:FIN
        return $st->rowCount() === 1;
    }
}
