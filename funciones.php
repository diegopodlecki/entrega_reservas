<?php
// funciones.php
// CRUD + métricas de estado para el sistema de reservas.
// Requiere db.php para $db (PDO SQLite).

require_once __DIR__ . '/db.php';

/**
 * NOTAS IMPORTANTES:
 * - Todas las funciones usan "global $db" (instancia PDO) que viene de db.php.
 * - Asegúrate que db.php define $db correctamente y NO devuelve/termina antes.
 * - Las funciones que reciben arrays (insertar/actualizar) esperan orden estricto:
 *   [nombre, apellido, dni, cargo, fecha, horario, espacio, duracion] (+ id al final en actualizar).
 *
 * SOBRE LA LÓGICA DE CONFLICTOS:
 * - "Duplicado" significa misma combinación de (fecha, horario, espacio).
 *   Útil para evitar dos reservas iniciando exactamente a la misma hora en el mismo lugar.
 * - "Solapamiento" (overlap) considera la DURACIÓN: dos intervalos se superponen
 *   si comparten algún minuto dentro del mismo día y espacio.
 *   Formalmente, con intervalos semiabiertos [inicio, fin):
 *     A solapa B si inicioA < finB y inicioB < finA.
 *   Esto permite que una reserva termine justo cuando otra comienza (finA == inicioB)
 *   sin considerarlo solapado.
 */

/* =======================
   UTILIDAD: duplicados
   ======================= */

/**
 * Verifica si existe una reserva duplicada (mismo fecha + horario + espacio).
 * Si $idExcluir se pasa, excluye ese ID (útil al actualizar).
 */
function existeReserva(string $fecha, string $horario, string $espacio, ?int $idExcluir = null): bool {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $fecha = trim($fecha);
    $horario = trim($horario);
    $espacio = trim($espacio);

    // Dos consultas: una general y otra que excluye un ID
    // (útil al actualizar para no contarse a sí misma como duplicada)

    if ($idExcluir !== null) {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM reservas
             WHERE fecha = ? AND horario = ? AND espacio = ? AND id <> ?"
        );
        $stmt->execute([$fecha, $horario, $espacio, $idExcluir]);
    } else {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM reservas
             WHERE fecha = ? AND horario = ? AND espacio = ?"
        );
        $stmt->execute([$fecha, $horario, $espacio]);
    }

    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Verifica si existe solapamiento (overlap) con otra reserva en el mismo día y espacio.
 * Compara intervalos calculados con horario (minutos desde 00:00) y duración.
 * Si $idExcluir se pasa, excluye ese ID (útil para actualizar).
 */
function existeSolapamientoReserva(string $fecha, string $horario, int $duracion, string $espacio, ?int $idExcluir = null): bool {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    // Normalizar entrada
    // Convertimos la hora "HH:MM" a minutos desde 00:00 para operar con intervalos.
    // Calculamos inicio y fin del NUEVO bloque solicitado.
    $horario = trim($horario);
    $espacio = trim($espacio);
    if ($duracion <= 0) { $duracion = 60; }
    [$h, $m] = array_map('intval', explode(':', $horario));
    $inicioNuevo = $h * 60 + $m;
    $finNuevo = $inicioNuevo + (int)$duracion;

    // Seleccionar reservas del MISMO DÍA y ESPACIO para comparar contra el nuevo intervalo.
    // Si $idExcluir se especifica, se omite esa fila (caso de edición).
    if ($idExcluir !== null) {
        $stmt = $db->prepare("SELECT id, horario, duracion FROM reservas WHERE fecha = ? AND espacio = ? AND id <> ?");
        $stmt->execute([trim($fecha), $espacio, $idExcluir]);
    } else {
        $stmt = $db->prepare("SELECT id, horario, duracion FROM reservas WHERE fecha = ? AND espacio = ?");
        $stmt->execute([trim($fecha), $espacio]);
    }

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Construimos el intervalo EXISTENTE en minutos
        [$hh, $mm] = array_map('intval', explode(':', $row['horario']));
        $inicioExistente = $hh * 60 + $mm;
        $durExistente = isset($row['duracion']) ? (int)$row['duracion'] : 60;
        $finExistente = $inicioExistente + $durExistente;

        // Regla de solapamiento con intervalos semiabiertos [inicio, fin):
        // Hay conflicto si comparten algún minuto:
        //   inicioNuevo < finExistente  &&  inicioExistente < finNuevo
        // Esto permite cola pegada: finExistente == inicioNuevo NO es solapado.
        if ($inicioNuevo < $finExistente && $inicioExistente < $finNuevo) {
            return true;
        }
    }

    return false;
}

/**
 * Devuelve detalles del primer solapamiento encontrado con otra reserva
 * del mismo día y espacio, o null si no hay solape.
 */
function encontrarSolapamientoReserva(string $fecha, string $horario, int $duracion, string $espacio, ?int $idExcluir = null): ?array {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $fecha = trim($fecha);
    $horario = trim($horario);
    $espacio = trim($espacio);
    if ($duracion <= 0) { $duracion = 60; }

    [$h, $m] = array_map('intval', explode(':', $horario));
    $inicioNuevo = $h * 60 + $m;
    $finNuevo = $inicioNuevo + (int)$duracion;

    if ($idExcluir !== null) {
        $stmt = $db->prepare("SELECT id, horario, duracion FROM reservas WHERE fecha = ? AND espacio = ? AND id <> ?");
        $stmt->execute([$fecha, $espacio, $idExcluir]);
    } else {
        $stmt = $db->prepare("SELECT id, horario, duracion FROM reservas WHERE fecha = ? AND espacio = ?");
        $stmt->execute([$fecha, $espacio]);
    }

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Convertimos la reserva existente a intervalo en minutos
        [$hh, $mm] = array_map('intval', explode(':', $row['horario']));
        $inicioExistente = $hh * 60 + $mm;
        $durExistente = isset($row['duracion']) ? (int)$row['duracion'] : 60;
        $finExistente = $inicioExistente + $durExistente;

        // Si hay solape, devolvemos un paquete con toda la información útil
        if ($inicioNuevo < $finExistente && $inicioExistente < $finNuevo) {
            return [
                'id' => (int)$row['id'],
                'horario' => $row['horario'],
                'duracion' => $durExistente,
                'inicio_existente' => $inicioExistente,
                'fin_existente' => $finExistente,
                // Incluimos también el intervalo nuevo solicitado para armar mensajes claros
                'inicio_nuevo' => $inicioNuevo,
                'fin_nuevo' => $finNuevo,
            ];
        }
    }

    return null;
}

/* ============
   CREATE
   ============ */

/**
 * Inserta una nueva reserva.
 * $data debe ser: [nombre, apellido, dni, cargo, fecha, horario, espacio, duracion]
 */
function insertarReserva(array $data): bool {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    // Validación mínima de longitud del array
    // Este método espera exactamente 8 elementos, en el orden especificado.
    if (count($data) < 8) {
        throw new InvalidArgumentException('insertarReserva: $data incompleto (se esperan 8 elementos).');
    }

    // Sanitización de datos
    $data[0] = htmlspecialchars(trim($data[0]), ENT_QUOTES, 'UTF-8'); // nombre
    $data[1] = htmlspecialchars(trim($data[1]), ENT_QUOTES, 'UTF-8'); // apellido
    $data[2] = preg_replace('/\D/', '', $data[2]); // dni: solo números
    $data[3] = htmlspecialchars(trim($data[3]), ENT_QUOTES, 'UTF-8'); // cargo
    $data[4] = htmlspecialchars(trim($data[4]), ENT_QUOTES, 'UTF-8'); // fecha
    $data[5] = htmlspecialchars(trim($data[5]), ENT_QUOTES, 'UTF-8'); // horario
    $data[6] = htmlspecialchars(trim($data[6]), ENT_QUOTES, 'UTF-8'); // espacio
    $data[7] = (int)$data[7]; // duración en minutos

    // Validar formato de fecha (YYYY-MM-DD)
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data[4])) {
        throw new InvalidArgumentException('Formato de fecha inválido.');
    }

    // Validar formato de hora (HH:MM)
    if (!preg_match('/^\d{2}:\d{2}$/', $data[5])) {
        throw new InvalidArgumentException('Formato de horario inválido.');
    }

    // Validar duplicado exacto (misma fecha, misma hora, mismo espacio)
    if (existeReserva($data[4], $data[5], $data[6])) {
        return false;
    }

    // Validar solapamiento por duración (mismo día y espacio)
    // Evita reservas que "se pisan" aunque comiencen en horas distintas.
    if (existeSolapamientoReserva($data[4], $data[5], $data[7], $data[6])) {
        return false;
    }

    $stmt = $db->prepare("
        INSERT INTO reservas (nombre, apellido, dni, cargo, fecha, horario, espacio, duracion)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    return $stmt->execute($data);
}

/* ============
   UPDATE
   ============ */

/**
 * Actualiza una reserva existente.
 * $data debe ser: [nombre, apellido, dni, cargo, fecha, horario, espacio, duracion, id]
 */
function actualizarReserva(array $data): bool {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    // Validación mínima
    // Este método espera 9 elementos, incluyendo el ID al final.
    if (count($data) < 9) {
        throw new InvalidArgumentException('actualizarReserva: $data incompleto (se esperan 9 elementos).');
    }

    $id = (int)$data[8];

    // Evitar duplicado distinto del mismo ID
    // Al actualizar, puede mantener su propio (fecha, hora, espacio),
    // pero no duplicar respecto a otra fila diferente.
    if (existeReserva($data[4], $data[5], $data[6], $id)) {
        return false;
    }

    // Evitar solapamiento con otras reservas del mismo día y espacio
    if (existeSolapamientoReserva($data[4], $data[5], (int)$data[7], $data[6], $id)) {
        return false;
    }

    $stmt = $db->prepare("
        UPDATE reservas
        SET nombre = ?, apellido = ?, dni = ?, cargo = ?, fecha = ?, horario = ?, espacio = ?, duracion = ?
        WHERE id = ?
    ");

    return $stmt->execute($data);
}

/* ============
   DELETE
   ============ */

function eliminarReserva(int $id): bool {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $stmt = $db->prepare("DELETE FROM reservas WHERE id = ?");
    return $stmt->execute([$id]);
}

/* ============
   READ
   ============ */

function listarReservas(): array {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $stmt = $db->query("SELECT * FROM reservas ORDER BY id DESC");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function obtenerReservaPorId(int $id) {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $stmt = $db->prepare("SELECT * FROM reservas WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/* ===========================
   MÉTRICAS PARA EL PANEL
   =========================== */

function contarReservas(): int {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $stmt = $db->query("SELECT COUNT(*) FROM reservas");
    return (int)$stmt->fetchColumn();
}

function contarReservasPorFecha(string $fecha): int {
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = ?");
    $stmt->execute([$fecha]);
    return (int)$stmt->fetchColumn();
}

function detectarConflictos(): array {
    // Detección avanzada: mismo día y espacio, intervalos que se solapan
    // Útil para armar paneles de estado y resaltar conflictos en la UI.
    global $db;

    if (!$db instanceof PDO) {
        throw new RuntimeException('Conexión a base de datos no inicializada ($db).');
    }

    $sql = "SELECT id, fecha, horario, duracion, espacio FROM reservas ORDER BY fecha, espacio, horario";
    $stmt = $db->query($sql);
    $reservas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $conflictos = [];

    // Comparar pares dentro del mismo (fecha, espacio)
    // Agrupamos por clave (fecha|espacio) para comparar dentro de cada grupo.
    $grupo = [];
    foreach ($reservas as $r) {
        $clave = trim($r['fecha']) . '|' . trim($r['espacio']);
        if (!isset($grupo[$clave])) $grupo[$clave] = [];
        $grupo[$clave][] = $r;
    }

    foreach ($grupo as $clave => $items) {
        $n = count($items);
        for ($i = 0; $i < $n; $i++) {
            $a = $items[$i];
            [$h1, $m1] = array_map('intval', explode(':', $a['horario']));
            $inicio1 = $h1 * 60 + $m1;
            $dur1 = isset($a['duracion']) ? (int)$a['duracion'] : 60;
            $fin1 = $inicio1 + $dur1;

            for ($j = $i + 1; $j < $n; $j++) {
                $b = $items[$j];
                [$h2, $m2] = array_map('intval', explode(':', $b['horario']));
                $inicio2 = $h2 * 60 + $m2;
                $dur2 = isset($b['duracion']) ? (int)$b['duracion'] : 60;
                $fin2 = $inicio2 + $dur2;

                if ($inicio1 < $fin2 && $inicio2 < $fin1) {
                    $conflictos[] = [
                        'fecha' => $a['fecha'],
                        'espacio' => $a['espacio'],
                        'idA' => (int)$a['id'], 'horarioA' => $a['horario'], 'duracionA' => $dur1,
                        'idB' => (int)$b['id'], 'horarioB' => $b['horario'], 'duracionB' => $dur2,
                    ];
                }
            }
        }
    }

    return $conflictos;
}
