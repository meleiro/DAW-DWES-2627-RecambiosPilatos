<?php
declare(strict_types=1);

/**
 * Importación de clientes desde un archivo CSV separado por punto y coma.
 *
 * La subida del fichero se valida en public/index.php. Esta clase recibe
 * la ruta temporal del archivo ya recibido por PHP.
 */
final class ImportadorCsv
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * EJ12 · Leer registros, insertar por lotes y continuar tras errores.
     *
     * @param string $ruta Ruta del archivo CSV temporal.
     * @return array Claves: aceptadas, rechazadas, errores.
     */
    /**
 * Importa clientes desde un archivo CSV a PostgreSQL.
 *
 * Los registros se procesan en lotes de 100.
 * Si un registro contiene errores, se rechaza individualmente
 * mediante SAVEPOINT, permitiendo continuar con la importación.
 *
 * @param string $ruta Ruta temporal del archivo CSV.
 * @return array Resumen de registros aceptados, rechazados y errores.
 */
public function importar(string $ruta): array
{
    // EJ12:INICIO

    // =========================================================
    // EJ12.1 - ABRIR EL FICHERO Y VALIDAR SU CABECERA
    // =========================================================

    // Abrimos el archivo en modo lectura binaria.
    //
    // r: read (lectura).
    // b: binary (modo binario).
    //
    // fopen() devuelve un recurso que permite acceder al archivo
    // o false si no se ha podido abrir.

    $archivo = fopen($ruta, 'rb');

    // Comprobamos si se ha podido abrir el archivo.

    if ($archivo === false) {

        throw new ErrorValidacion([
            'csv' => 'No se pudo abrir el archivo'
        ]);
    }

    // El try exterior protege toda la importación.
    //
    // Si se produce un error inesperado, el catch exterior
    // deshará la transacción que esté abierta.
    //
    // El finally garantiza que el archivo se cierre siempre.

    try {

        // -----------------------------------------------------
        // COMPROBAR SI EL ARCHIVO CONTIENE BOM UTF-8
        // -----------------------------------------------------

        // Leemos los tres primeros bytes del archivo.
        //
        // Algunos programas, como Excel, pueden añadir al inicio
        // de los archivos UTF-8 una marca denominada BOM.
        //
        // Esta marca está formada por los bytes:
        //
        // EF BB BF

        $inicio = fread($archivo, 3);

        // Si los tres primeros bytes no corresponden al BOM,
        // significa que hemos leído parte del contenido real.
        //
        // En ese caso debemos volver al principio del archivo
        // para no perder esos tres primeros bytes.

        if ($inicio !== "\xEF\xBB\xBF") {

            rewind($archivo);
        }

        // -----------------------------------------------------
        // LEER LA CABECERA DEL CSV
        // -----------------------------------------------------

        // fgetcsv() lee un registro CSV y devuelve un array.
        //
        // Parámetros:
        //
        // $archivo : recurso del archivo abierto.
        // 0        : sin límite explícito de longitud.
        // ';'      : separador de los campos.
        // '"'      : delimitador de campos entrecomillados.
        // ''       : desactiva el escape propietario.
        //
        // Al ser la primera lectura, obtenemos la cabecera.

        $cabecera = fgetcsv($archivo, 0, ';', '"', '');

        // Definimos los nombres de las columnas que debe
        // contener obligatoriamente el archivo CSV.

        $campos = [
            'nombre',
            'apellidos',
            'email',
            'telefono'
        ];

        // Comparamos estrictamente los dos arrays.
        //
        // Deben coincidir tanto los nombres de los campos
        // como el orden en el que aparecen.
        //
        // Si la cabecera no es correcta, rechazamos todo
        // el archivo antes de realizar ninguna inserción.

        if ($cabecera !== $campos) {

            throw new ErrorValidacion([
                'csv' => 'Cabecera esperada: nombre, apellidos, email, telefono'
            ]);
        }


        // =====================================================
        // EJ12.2 - PREPARAR EL INSERT Y LOS CONTADORES
        // =====================================================

        // Preparamos la sentencia SQL que utilizaremos
        // para insertar los clientes en la base de datos.
        //
        // No incluimos el id ni la fecha_alta porque
        // PostgreSQL genera esos valores automáticamente.
        //
        // Preparamos la consulta fuera del bucle para poder
        // reutilizarla con todos los registros del archivo.

        $st = $this->pdo->prepare(
            'INSERT INTO clientes (
                nombre,
                apellidos,
                email,
                telefono
            )
            VALUES (
                :nombre,
                :apellidos,
                :email,
                :telefono
            )'
        );

        // Creamos un array asociativo para almacenar
        // el resultado de la importación.
        //
        // aceptadas: clientes insertados correctamente.
        // rechazadas: clientes que no se han podido insertar.
        // errores: información detallada de cada rechazo.

        $resultado = [
            'aceptadas' => 0,
            'rechazadas' => 0,
            'errores' => []
        ];

        // Inicializamos el contador de registros.
        //
        // La cabecera corresponde al registro número 1.
        // Por tanto, el primer cliente será el registro 2.

        $registro = 1;

        // Inicializamos el contador de registros del lote.
        //
        // Cada lote estará formado por un máximo
        // de 100 registros, válidos o rechazados.

        $lote = 0;


        // =====================================================
        // EJ12.3 - LEER LOS REGISTROS DEL ARCHIVO
        // =====================================================

        // Recorremos el archivo utilizando un bucle while.
        //
        // En cada iteración, fgetcsv() lee un registro
        // y almacena sus campos en el array $fila.
        //
        // Cuando no quedan registros, devuelve false.
        //
        // Utilizamos !== para realizar una comparación estricta.

        while (($fila = fgetcsv(
            $archivo,
            0,
            ';',
            '"',
            ''
        )) !== false) {

            // Incrementamos el número de registro.
            //
            // Este número nos permitirá identificar
            // qué registro contiene un error.

            ++$registro;

            // -------------------------------------------------
            // ABRIR UNA TRANSACCIÓN SI COMIENZA UN NUEVO LOTE
            // -------------------------------------------------

            // Solamente abrimos una transacción cuando
            // el contador del lote vale cero.
            //
            // No podemos abrir una transacción en cada
            // iteración porque podría existir otra activa.

            if ($lote === 0) {

                $this->pdo->beginTransaction();
            }


            // =================================================
            // EJ12.4 - PROCESAR CADA REGISTRO CON SAVEPOINT
            // =================================================

            // Creamos un punto de guardado dentro
            // de la transacción actual.
            //
            // Si el cliente contiene algún error,
            // podremos volver a este punto sin perder
            // los clientes procesados anteriormente.
            //
            // Utilizamos exec() porque ejecutamos una
            // instrucción SQL que no devuelve registros.

            $this->pdo->exec('SAVEPOINT fila_csv');

            // Este try interior protege únicamente
            // las operaciones del cliente actual.
            //
            // De esta forma podemos gestionar sus errores
            // sin interrumpir toda la importación.

            try {

                // ---------------------------------------------
                // VALIDAR EL NÚMERO DE CAMPOS
                // ---------------------------------------------

                // Comprobamos que el registro contiene
                // exactamente el mismo número de campos
                // que la cabecera.
                //
                // En nuestro caso deben existir cuatro:
                // nombre, apellidos, email y telefono.

                if (count($fila) !== count($campos)) {

                    throw new ErrorValidacion([
                        'csv' => 'Número de campos incorrecto'
                    ]);
                }

                // ---------------------------------------------
                // VALIDAR EL FORMATO DE LOS CAMPOS
                // ---------------------------------------------

                // Recorremos todos los valores del registro.

                foreach ($fila as $valor) {

                    // Comprobamos tres condiciones:
                    //
                    // 1. Que el valor sea una cadena de texto.
                    //
                    // 2. Que tenga una codificación UTF-8 válida.
                    //
                    // 3. Que no contenga bytes nulos.
                    //
                    // PostgreSQL no admite bytes nulos
                    // dentro de sus campos de texto.

                    if (
                        !is_string($valor)
                        || preg_match('//u', $valor) !== 1
                        || str_contains($valor, "\0")
                    ) {

                        throw new ErrorValidacion([
                            'csv' => 'Formato de campo no válido'
                        ]);
                    }
                }

                // ---------------------------------------------
                // CONVERTIR LA FILA EN UN ARRAY ASOCIATIVO
                // ---------------------------------------------

                // array_combine() combina dos arrays.
                //
                // El primer array contiene las claves.
                // El segundo array contiene los valores.
                //
                // Por ejemplo:
                //
                // $campos = [
                //     'nombre',
                //     'apellidos',
                //     'email',
                //     'telefono'
                // ];
                //
                // $fila = [
                //     'Marta',
                //     'Pérez',
                //     'marta@example.com',
                //     '600123456'
                // ];
                //
                // El resultado será:
                //
                // [
                //     'nombre' => 'Marta',
                //     'apellidos' => 'Pérez',
                //     'email' => 'marta@example.com',
                //     'telefono' => '600123456'
                // ]

                $datos = array_combine($campos, $fila);

                // ---------------------------------------------
                // VALIDAR LOS DATOS DEL CLIENTE
                // ---------------------------------------------

                // Reutilizamos la función validarFicha()
                // que ya existe en validation.php.
                //
                // Esta función comprueba los campos
                // obligatorios, las longitudes máximas
                // y el formato del correo electrónico.
                //
                // Si los datos no son válidos, lanza
                // una excepción de tipo ErrorValidacion.
                //
                // Si son correctos, devuelve los datos
                // validados y normalizados.

                $datos = validarFicha('clientes', $datos);

                // ---------------------------------------------
                // INSERTAR EL CLIENTE EN POSTGRESQL
                // ---------------------------------------------

                // Ejecutamos la sentencia preparada.
                //
                // Las claves del array $datos coinciden
                // con los marcadores de la consulta SQL:
                //
                // :nombre
                // :apellidos
                // :email
                // :telefono
                //
                // Si existe un correo duplicado,
                // PostgreSQL lanzará una PDOException.

                $st->execute($datos);

                // Si llegamos a este punto, significa que
                // el cliente se ha insertado correctamente
                // dentro de la transacción actual.

                $resultado['aceptadas']++;


            // =================================================
            // EJ12.5 - GESTIONAR LOS ERRORES DEL REGISTRO
            // =================================================

            } catch (ErrorValidacion | PDOException $e) {

                // Este catch puede capturar dos tipos
                // diferentes de excepciones:
                //
                // ErrorValidacion:
                // errores detectados por nuestra aplicación.
                //
                // PDOException:
                // errores detectados por la base de datos.

                // ---------------------------------------------
                // COMPROBAR EL TIPO DE ERROR DE POSTGRESQL
                // ---------------------------------------------

                // No todos los errores de base de datos
                // deben tratarse como clientes rechazados.
                //
                // Un correo duplicado permite continuar,
                // pero una pérdida de conexión o una tabla
                // inexistente deben detener la importación.

                if ($e instanceof PDOException) {

                    // Recuperamos los dos primeros caracteres
                    // del código SQLSTATE.
                    //
                    // Por ejemplo:
                    //
                    // 23505 -> 23
                    // 22001 -> 22
                    // 08006 -> 08

                    $clase = substr(
                        (string) $e->getCode(),
                        0,
                        2
                    );

                    // Solamente permitimos recuperar
                    // los errores pertenecientes a:
                    //
                    // Clase 22: errores relacionados con datos.
                    // Clase 23: errores de integridad.
                    //
                    // Si pertenece a otra clase, relanzamos
                    // la excepción al catch exterior.

                    if (!in_array($clase, ['22', '23'], true)) {

                        throw $e;
                    }
                }

                // ---------------------------------------------
                // RECUPERAR EL PUNTO DE GUARDADO
                // ---------------------------------------------

                // Deshacemos las operaciones realizadas
                // desde el SAVEPOINT del cliente actual.
                //
                // Esto es especialmente importante
                // en PostgreSQL, porque después de un error
                // SQL la transacción queda en estado abortado.
                //
                // ROLLBACK TO SAVEPOINT permite recuperar
                // la transacción y continuar con el siguiente
                // registro sin perder los anteriores.

                $this->pdo->exec(
                    'ROLLBACK TO SAVEPOINT fila_csv'
                );

                // Incrementamos el número de clientes
                // que no se han podido importar.

                $resultado['rechazadas']++;

                // ---------------------------------------------
                // OBTENER EL MOTIVO DEL ERROR
                // ---------------------------------------------

                // Si es un error de validación, recuperamos
                // los mensajes almacenados en $e->errores.

                if ($e instanceof ErrorValidacion) {

                    // implode() convierte el array de errores
                    // en una única cadena de texto.
                    //
                    // Utilizamos un espacio para separar
                    // los diferentes mensajes.

                    $motivo = implode(' ', $e->errores);

                } else {

                    // Si es una PDOException, utilizamos
                    // la función mensajeBD() del proyecto.
                    //
                    // Esta función transforma los errores
                    // técnicos de PostgreSQL en mensajes
                    // comprensibles para el usuario.

                    $motivo = mensajeBD($e);
                }

                // ---------------------------------------------
                // ALMACENAR EL DETALLE DEL ERROR
                // ---------------------------------------------

                // Añadimos un nuevo elemento al array errores.
                //
                // Guardamos el número del registro
                // y el motivo por el que se ha rechazado.
                //
                // Estos datos se mostrarán posteriormente
                // en la vista importar.php.

                $resultado['errores'][] = [
                    'registro' => $registro,
                    'motivo' => $motivo
                ];
            }

            // -------------------------------------------------
            // LIBERAR EL PUNTO DE GUARDADO
            // -------------------------------------------------

            // Una vez procesado el cliente, eliminamos
            // su punto de guardado.
            //
            // Esta instrucción se ejecuta tanto si el cliente
            // ha sido aceptado como si ha sido rechazado
            // por un error recuperable.
            //
            // RELEASE no confirma la transacción.
            // La transacción del lote sigue abierta.

            $this->pdo->exec(
                'RELEASE SAVEPOINT fila_csv'
            );

            // -------------------------------------------------
            // INCREMENTAR EL CONTADOR DEL LOTE
            // -------------------------------------------------

            // Contabilizamos el registro procesado.
            //
            // Se cuentan tanto los clientes aceptados
            // como los rechazados.

            $lote++;

            // -------------------------------------------------
            // CONFIRMAR EL LOTE CADA 100 REGISTROS
            // -------------------------------------------------

            // Si hemos procesado 100 registros,
            // confirmamos la transacción actual.
            //
            // Todos los clientes válidos de este lote
            // quedarán guardados definitivamente.

            if ($lote === 100) {

                $this->pdo->commit();

                // Reiniciamos el contador.
                //
                // En la siguiente iteración, al valer cero,
                // se abrirá una nueva transacción.

                $lote = 0;
            }

        } // FIN DEL WHILE


        // =====================================================
        // EJ12.6 - FINALIZAR LA IMPORTACIÓN
        // =====================================================

        // Cuando fgetcsv() devuelve false, puede significar
        // que hemos llegado al final del archivo o que
        // se ha producido un problema durante la lectura.
        //
        // feof() comprueba si hemos alcanzado realmente
        // el final del archivo.
        //
        // EOF significa End Of File.

        if (!feof($archivo)) {

            throw new RuntimeException(
                'Error durante la lectura del archivo CSV'
            );
        }

        // -----------------------------------------------------
        // CONFIRMAR EL ÚLTIMO LOTE PARCIAL
        // -----------------------------------------------------

        // Es posible que el número total de registros
        // no sea múltiplo de 100.
        //
        // Por ejemplo, si tenemos 205 registros:
        //
        // Primer lote:  100 registros.
        // Segundo lote: 100 registros.
        // Tercer lote:    5 registros.
        //
        // Los dos primeros lotes se han confirmado
        // dentro del while.
        //
        // Aquí confirmamos los cinco registros restantes.

        if ($lote > 0) {

            $this->pdo->commit();
        }

        // -----------------------------------------------------
        // DEVOLVER EL RESULTADO DE LA IMPORTACIÓN
        // -----------------------------------------------------

        // Devolvemos el array asociativo con:
        //
        // - Número de clientes aceptados.
        // - Número de clientes rechazados.
        // - Detalle de los errores encontrados.
        //
        // El controlador recibirá este array y lo utilizará
        // para mostrar el resultado de la importación.

        return $resultado;


    // =========================================================
    // GESTIONAR LOS ERRORES GENERALES DE LA IMPORTACIÓN
    // =========================================================

    } catch (Throwable $e) {

        // Este catch exterior captura los errores
        // inesperados que no hemos podido recuperar
        // durante el procesamiento de un registro.
        //
        // Throwable permite capturar tanto excepciones
        // como errores de PHP.

        // Comprobamos si existe una transacción activa.
        //
        // Si existe, deshacemos todas las operaciones
        // realizadas dentro del lote actual.
        //
        // Los lotes confirmados anteriormente mediante
        // commit() no se deshacen.

        if ($this->pdo->inTransaction()) {

            $this->pdo->rollBack();
        }

        // Relanzamos la excepción original para que
        // el controlador pueda gestionar el error
        // e informar al usuario.

        throw $e;


    // =========================================================
    // CERRAR SIEMPRE EL ARCHIVO
    // =========================================================

    } finally {

        // El bloque finally se ejecuta siempre:
        //
        // - Si la importación termina correctamente.
        // - Si se produce una excepción.
        // - Incluso si se ejecuta un return dentro del try.
        //
        // De esta forma garantizamos que el recurso
        // asociado al archivo se libera correctamente.

        fclose($archivo);
    }

    // EJ12:FIN
}
}
