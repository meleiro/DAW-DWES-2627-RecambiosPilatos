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
    public function importar(string $ruta): array
    {
        // EJ12:INICIO

        // TODO EJ12.1 — Abrir el fichero y validar su cabecera.
        // - $ruta es la ruta temporal validada por el controlador, no el nombre
        //   original del archivo. Abre con fopen() en modo rb.
        // - Si no se puede abrir, lanza ErrorValidacion.
        // - Prevé un try/finally para cerrar el recurso con fclose().
        // - Admite opcionalmente el BOM UTF-8: bytes EF BB BF al inicio.
        // - Lee la cabecera con fgetcsv(): longitud 0, separador ';',
        //   delimitador de campos '"' y escape vacío ''.
        // - Comprueba que sea exactamente nombre;apellidos;email;telefono.
        // - Si es incorrecta, rechaza todo el archivo antes de insertar.

        // TODO EJ12.2 — Preparar el INSERT y los contadores.
        // - Prepara una única sentencia INSERT INTO clientes con marcadores
        //   para nombre, apellidos, email y telefono. No incluyas id ni fecha_alta.
        // - Inicializa un array resultado con aceptadas = 0, rechazadas = 0
        //   y errores = []. Inicializa también el contador de lote a cero.
        // - La cabecera cuenta como registro 1; el primer cliente es registro 2.

        // TODO EJ12.3 — Leer los registros y gestionar lotes de 100.
        // - Recorre el fichero con while y fgetcsv() hasta que devuelva false.
        // - No uses explode(): los campos pueden contener ; entre comillas.
        // - Incrementa el número de registro por cada lectura de fgetcsv().
        //   Un registro entrecomillado puede ocupar varias líneas físicas.
        // - Si comienza un lote nuevo, abre una transacción.
        // - Cuenta los registros procesados (válidos y rechazados).
        // - Al alcanzar 100, confirma con commit() y reinicia el contador.
        // - Al terminar, confirma el lote parcial si contiene registros.
        // - Si la lectura termina sin EOF, trátalo como error inesperado.

        // TODO EJ12.4 — Procesar cada registro dentro de un SAVEPOINT.
        // - Antes de validar o insertar, crea SAVEPOINT fila_csv con exec().
        // - Comprueba que el número de campos coincide con la cabecera.
        // - Comprueba que los campos son cadenas UTF-8 válidas sin bytes NUL.
        // - Usa array_combine() para convertir cabecera y fila en un array
        //   asociativo. Reutiliza validarFicha('clientes', ...) para validar.
        // - Ejecuta el INSERT preparado con los valores validados.
        // - Incrementa aceptadas si se inserta correctamente.

        // TODO EJ12.5 — Recuperar la transacción si falla un registro.
        // - Captura ErrorValidacion y PDOException en un try/catch interior.
        // - Solo trata como rechazos individuales los errores de validación
        //   y SQLSTATE de clase 22 (datos) o 23 (integridad, p. ej. 23505).
        // - Para esos errores, ejecuta ROLLBACK TO SAVEPOINT fila_csv antes
        //   de continuar. PostgreSQL no permite seguir en un lote abortado.
        // - Incrementa rechazadas y añade a errores un array con las claves
        //   registro (número) y motivo (texto). Usa $e->errores o mensajeBD().
        // - Tras cada registro procesado, libera el punto de guardado con
        //   RELEASE SAVEPOINT fila_csv, tanto si fue válido como rechazado.
        // - Si se pierde la conexión u ocurre otro fallo inesperado, relanza
        //   la excepción; no lo contabilices como un simple cliente inválido.

        // TODO EJ12.6 — Finalizar y devolver el resumen.
        // - Confirma el último lote pendiente antes de devolver resultado.
        // - En el catch exterior, deshaz el lote abierto con rollBack() si
        //   inTransaction() es true y relanza la excepción. Los lotes ya
        //   confirmados no se deshacen.
        // - Cierra siempre el fichero en finally.
        // - Devuelve el array con aceptadas, rechazadas y errores. La vista
        //   importar.php utiliza exactamente esas claves.

        // PRUEBAS (base de pruebas):
        // 1. ejemplos/clientes.csv: dos válidos, un duplicado y un email inválido
        //    si se parte de los clientes iniciales sin importaciones previas.
        // 2. Válido, duplicado, válido: el tercero debe entrar (SAVEPOINT).
        // 3. Cabecera incorrecta: ninguna inserción.
        // 4. Campo entrecomillado con ';': debe leerse como un solo campo.
        // 5. 205 registros válidos: lotes de 100, 100 y 5 confirmados.
        // Retira Pendiente únicamente cuando hayas completado los TODO.

        throw new Pendiente(
            'EJ12: Leer CSV por registros y usar SAVEPOINT para errores por fila.'
        );

        // EJ12:FIN
    }
}
