<?php
// API JSON para agenda.html (PHP 7.4+ con PDO/MySQL)
declare(strict_types=1);
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out($data, int $code = 200) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 422) { out(['error' => $msg], $code); }

// ---- Validaciones del lado del servidor (las del navegador no bastan) ----
function text(array $in, string $k, int $max): string {
  $v = trim((string)($in[$k] ?? ''));
  if ($v === '' || mb_strlen($v) > $max) fail("Campo vacío o demasiado largo: $k");
  return $v;
}
function phone(array $in, string $k): string {
  $v = text($in, $k, 25);
  if (!preg_match('/^\d{7,15}$/', preg_replace('/[\s()-]/', '', $v))) fail("Teléfono inválido: $k");
  return $v;
}
function intval_in(array $in, string $k): int {
  $v = (string)($in[$k] ?? '');
  if (!ctype_digit($v)) fail("Número inválido: $k");
  return (int)$v;
}
function fecha(array $in): string {
  $d = intval_in($in, 'dia'); $m = intval_in($in, 'mes'); $a = intval_in($in, 'anio');
  if ($a < 1900 || $a > 2100 || !checkdate($m, $d, $a)) fail('La fecha no existe en el calendario.');
  return sprintf('%04d-%02d-%02d', $a, $m, $d);
}

try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
} catch (PDOException $e) {
  error_log($e->getMessage());
  fail('No se pudo conectar a la base de datos.', 500);
}

$a = $_GET['a'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

try {
  switch ($a) {

    // INSERT de un contacto
    case 'contacto':
      if ($method !== 'POST') fail('Método no permitido', 405);
      $sexo = text($in, 'sexo', 10);
      if (!in_array($sexo, ['Masculino', 'Femenino'], true)) fail('Sexo inválido');
      $nac = text($in, 'nacimiento', 10);
      $dt = DateTime::createFromFormat('!Y-m-d', $nac);
      if (!$dt || $dt->format('Y-m-d') !== $nac || $nac < '1900-01-01' || $nac > date('Y-m-d')) fail('Fecha de nacimiento inválida');
      $ext = text($in, 'extension', 6);
      if (!ctype_digit($ext)) fail('Extensión inválida');
      $correo = text($in, 'correo', 120);
      if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) fail('Correo inválido');

      $st = $pdo->prepare(
        'INSERT INTO contactos (nombre, domicilio, telefono, celular, sexo, fecha_nacimiento,
                                empresa, puesto, domicilio_trabajo, telefono_trabajo, extension, correo)
         VALUES (:nombre, :domicilio, :telefono, :celular, :sexo, :nac,
                 :empresa, :puesto, :dom_trab, :tel_trab, :ext, :correo)'
      );
      $st->execute([
        ':nombre' => text($in, 'nombre', 120), ':domicilio' => text($in, 'domicilio', 200),
        ':telefono' => phone($in, 'telefono'), ':celular' => phone($in, 'celular'),
        ':sexo' => $sexo, ':nac' => $nac,
        ':empresa' => text($in, 'empresa', 120), ':puesto' => text($in, 'puesto', 100),
        ':dom_trab' => text($in, 'domicilioL', 200), ':tel_trab' => phone($in, 'telefonoL'),
        ':ext' => $ext, ':correo' => $correo,
      ]);
      out(['id' => (int)$pdo->lastInsertId()], 201);

    // Lista para el <select> de la agenda
    case 'contactos':
      out($pdo->query('SELECT id, nombre FROM contactos ORDER BY nombre')->fetchAll());

    // INSERT de un evento
    case 'evento':
      if ($method !== 'POST') fail('Método no permitido', 405);
      $cid = intval_in($in, 'contacto');
      $hora = text($in, 'hora', 5);
      if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) fail('Hora inválida');
      $chk = $pdo->prepare('SELECT 1 FROM contactos WHERE id = :id');
      $chk->execute([':id' => $cid]);
      if (!$chk->fetchColumn()) fail('El contacto no existe');

      $st = $pdo->prepare(
        'INSERT INTO eventos (contacto_id, fecha, hora, lugar, nota)
         VALUES (:cid, :fecha, :hora, :lugar, :nota)'
      );
      $st->execute([
        ':cid' => $cid, ':fecha' => fecha($in), ':hora' => $hora,
        ':lugar' => text($in, 'lugar', 150), ':nota' => text($in, 'nota', 500),
      ]);
      out(['id' => (int)$pdo->lastInsertId()], 201);

    // Búsqueda de contactos por nombre (ignora mayúsculas y acentos por la colación)
    case 'buscar_contactos':
      $q = text($_GET, 'nombre', 120);
      $st = $pdo->prepare(
        'SELECT nombre, empresa, telefono_trabajo, extension, correo
           FROM contactos WHERE nombre LIKE :q ORDER BY nombre'
      );
      $st->execute([':q' => '%' . addcslashes($q, '%_\\') . '%']);
      out($st->fetchAll());

    // Búsqueda de eventos por día, mes y año
    case 'buscar_eventos':
      $st = $pdo->prepare(
        "SELECT DAY(fecha) AS dia, MONTH(fecha) AS mes, YEAR(fecha) AS anio,
                TIME_FORMAT(hora, '%H:%i') AS hora, lugar, nota
           FROM eventos WHERE fecha = :f ORDER BY hora"
      );
      $st->execute([':f' => fecha($_GET)]);
      out($st->fetchAll());

    default:
      fail('Acción no válida', 404);
  }
} catch (PDOException $e) {
  error_log($e->getMessage());
  fail('Error en la base de datos.', 500);
}
