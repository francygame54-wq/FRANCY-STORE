<?php
/* ==========================================================
   FRANCY STORE · puente con Play Zone
   Sube este archivo al MISMO hosting que tu index.html.
   La API key vive SOLO aquí (nunca en el index.html).
   ========================================================== */

// ====== CONFIGURA AQUÍ ======
const PZ_API_KEY   = 'pz_bd843118ec0226b907b15ef4914a80e3712c3c8c1e25fb09';       // tu API key de Play Zone
const ADMIN_TOKEN  = 't7kC4wF8As@101124';        // inventa una clave larga; la pondrás también en Ajustes del panel admin
const ALLOW_ORIGIN = '*';                               // mejor tu dominio, ej. 'https://tuweb.com'
// ============================

const PZ_API = 'https://playzone.bbfamouss.com/api/';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . ALLOW_ORIGIN);
header('Access-Control-Allow-Headers: Content-Type, X-Admin-Token');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Cache-Control: no-store');

function out(int $code, array $j): void {
    http_response_code($code);
    echo json_encode($j, JSON_UNESCAPED_UNICODE);
    exit;
}
function err(int $code, string $msg, array $extra = []): void {
    out($code, array_merge(['Status' => 'Error', 'Error' => $msg], $extra));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

// carpeta privada para datos
$dir = __DIR__ . '/pz_data';
if (!is_dir($dir)) {
    @mkdir($dir, 0700, true);
    @file_put_contents($dir . '/.htaccess',
        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

/* ---------- Callback de Play Zone (reembolsos). Solo registra, no actúa. ---------- */
if (isset($_GET['cb'])) {
    $oid = preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['Order_id'] ?? ''));
    @file_put_contents($dir . '/callbacks.log', date('c') . " reembolso Order_id=$oid\n", FILE_APPEND | LOCK_EX);
    http_response_code(200);
    echo 'ok';
    exit;
}

/* ---------- Seguridad ---------- */
if (PZ_API_KEY === 'pz_PEGA_AQUI_TU_API_KEY') err(500, 'Falta configurar PZ_API_KEY en playzone.php');
if (ADMIN_TOKEN === 'CAMBIA-ESTA-CLAVE-LARGA') err(500, 'Cambia ADMIN_TOKEN en playzone.php');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') err(405, 'Usa POST');
$tok = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
if (!hash_equals(ADMIN_TOKEN, $tok)) { usleep(700000); err(401, 'Clave del servidor incorrecta'); }

$raw = file_get_contents('php://input');
if (strlen($raw) > 65536) err(413, 'Petición demasiado grande');
$in = json_decode($raw, true);
if (!is_array($in)) $in = [];

/* ---------- Llamada a Play Zone ---------- */
function pz(array $p): array {
    $ch = curl_init(PZ_API);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-API-Key: ' . PZ_API_KEY],
        CURLOPT_POSTFIELDS     => json_encode($p),
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['http' => $http, 'json' => json_decode((string)$body, true) ?: [], 'net' => $body === false];
}
// reenvía la respuesta de Play Zone sin confundir su 401/403 con el de tu clave de servidor
function relay(array $r): void {
    if ($r['net']) err(502, 'Play Zone no respondió');
    if ($r['http'] === 401 || $r['http'] === 403) {
        err(502, 'Play Zone rechazó tu API key o tu cuenta no es de revendedor: ' . ($r['json']['Error'] ?? ''));
    }
    out($r['http'] ?: 502, $r['json']);
}
function cb_url(): string {
    return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['SCRIPT_NAME'] ?? '/playzone.php') . '?cb=1';
}

$a = (string)($in['a'] ?? '');

switch ($a) {

case 'balance':
    relay(pz(['Action' => 'Get_balance']));
    break;

case 'catalogo': {
    $f = $dir . '/catalogo.json';
    if (is_file($f) && time() - filemtime($f) < 300) {
        echo file_get_contents($f);
        exit;
    }
    $r = pz(['Action' => 'Get_productos', 'Category_id' => 'all']);
    if (!$r['net'] && $r['http'] === 200 && ($r['json']['Status'] ?? '') === 'Success') {
        @file_put_contents($f, json_encode($r['json'], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
    relay($r);
    break;
}

case 'status': {
    $oid = (string)($in['order'] ?? '');
    if (!preg_match('/^[A-Za-z0-9]{3,30}$/', $oid)) err(400, 'Order_id inválido');
    relay(pz(['Action' => 'Get_orden_status', 'Order_id' => $oid]));
    break;
}

case 'enviar': {
    $ref  = (string)($in['ref'] ?? '');
    $prod = (int)($in['product'] ?? 0);
    $data = $in['data'] ?? null;
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $ref) || $prod < 1 || !is_array($data) || !$data) {
        err(400, 'Faltan datos para crear la orden');
    }
    foreach ($data as $k => $v) {
        if (!is_scalar($v) || trim((string)$v) === '' || strlen((string)$v) > 255) err(400, "Dato inválido: $k");
    }

    // Candado: evita que un doble clic o dos dispositivos compren dos veces el mismo pedido
    $fh = fopen($dir . '/orders.json', 'c+');
    if (!$fh) err(500, 'No se puede escribir en pz_data/');
    flock($fh, LOCK_EX);
    $map = json_decode((string)stream_get_contents($fh), true) ?: [];

    if (isset($map[$ref])) {
        flock($fh, LOCK_UN); fclose($fh);
        out(200, ['Status' => 'Success', 'Order_id' => $map[$ref], 'Duplicado' => true]);
    }

    $p = ['Action' => 'Enviar_orden', 'Product_id' => $prod, 'Data' => $data, 'Callback_url' => cb_url()];
    if (isset($in['price']) && is_numeric($in['price']) && $in['price'] > 0) {
        $p['Reseller_price'] = round((float)$in['price'], 2);
    }
    $r = pz($p);

    if ($r['net']) {
        flock($fh, LOCK_UN); fclose($fh);
        err(502, 'Play Zone no respondió: revisa su historial antes de reintentar');
    }
    if ($r['http'] === 200 && !empty($r['json']['Order_id'])) {
        $map[$ref] = (string)$r['json']['Order_id'];
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, json_encode($map));
    }
    flock($fh, LOCK_UN); fclose($fh);
    relay($r);
    break;
}

default:
    err(400, 'Acción desconocida');
}
