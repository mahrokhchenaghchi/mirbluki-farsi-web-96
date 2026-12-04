<?php
/**
 * JOMA — API اعلان (سمت کاربر)
 * =========================================================================
 * مسیر: api/notify_user.php
 *
 * الگوی امنیتی هم‌راست با api/jooje.php:
 *   · بدون کاربر ⇒ 401 AUTH_REQUIRED
 *   · فقط GET و POST با CSRF
 *   · هیچ شناسهٔ کاربر از ورودی پذیرفته نمی‌شود — از session
 *   · Cache-Control: no-store
 *
 * اکشن‌ها (GET):  count | list | status
 * اکشن‌ها (POST): read | read_all | reset_engagement
 */

require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$u = current_user();
if (!$u) {
    http_response_code(401);
    echo json_encode(array('ok' => false, 'error' => 'AUTH_REQUIRED'), JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('ntf_unread_count')) {
    http_response_code(503);
    echo json_encode(array('ok' => false, 'error' => 'ENGINE_NOT_READY'), JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = (int) $u['id'];
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
$action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'count';

try {

    /* ---------------- GET ---------------- */
    if ($method === 'GET') {

        if ($action === 'count') {
            echo json_encode(array(
                'ok'     => true,
                'unread' => ntf_unread_count($uid),
            ), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'list') {
            $unreadOnly = !empty($_GET['unread']);
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
            $rows = ntf_for_user($uid, $unreadOnly, $limit, 0);

            $out = array();
            foreach ($rows as $r) {
                $out[] = array(
                    'id'       => (int) $r['id'],
                    'title'    => (string) $r['title'],
                    'body'     => (string) $r['body'],
                    'url'      => (ntf_is_safe_internal_url($r['url']) ? (string) $r['url'] : ''),
                    'category' => (string) $r['category'],
                    'is_read'  => (int) $r['is_read'] === 1,
                    'created'  => (string) $r['created_at'],
                );
            }
            echo json_encode(array('ok' => true, 'items' => $out, 'count' => count($out)), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'status') {
            $st = ntf_user_status($uid);
            echo json_encode(array('ok' => true, 'status' => $st), JSON_UNESCAPED_UNICODE);
            exit;
        }

        http_response_code(400);
        echo json_encode(array('ok' => false, 'error' => 'BAD_ACTION'), JSON_UNESCAPED_UNICODE);
        exit;
    }

    /* ---------------- POST ---------------- */
    if ($method === 'POST') {
        // CSRF: با هدر X-CSRF-Token یا فیلد _csrf
        if (!ntf_api_csrf_ok()) {
            http_response_code(403);
            echo json_encode(array('ok' => false, 'error' => 'CSRF_FAILED'), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'read') {
            $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array('ok' => false, 'error' => 'BAD_ID'), JSON_UNESCAPED_UNICODE);
                exit;
            }
            if (!ntf_get_owned($uid, $id)) {
                // شناسهٔ کاربر دیگر = همان پاسخ «پیدا نشد» (بدون افشا)
                http_response_code(404);
                echo json_encode(array('ok' => false, 'error' => 'NOT_FOUND'), JSON_UNESCAPED_UNICODE);
                exit;
            }
            ntf_mark_read($uid, $id);
            echo json_encode(array('ok' => true, 'unread' => ntf_unread_count($uid)), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'read_all') {
            ntf_mark_read($uid, 0);
            echo json_encode(array('ok' => true, 'unread' => 0), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'reset_engagement') {
            ntf_eng_reset_self($uid);
            echo json_encode(array('ok' => true, 'level' => ntf_eng_level($uid)), JSON_UNESCAPED_UNICODE);
            exit;
        }

        http_response_code(400);
        echo json_encode(array('ok' => false, 'error' => 'BAD_ACTION'), JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(405);
    echo json_encode(array('ok' => false, 'error' => 'METHOD_NOT_ALLOWED'), JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    @error_log('[JOMA NTF] api/notify_user: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(array('ok' => false, 'error' => 'SERVER_ERROR'), JSON_UNESCAPED_UNICODE);
}

/* ------------------------------------------------------------------ */

/**
 * بررسی CSRF برای درخواست API.
 * از توکن نشست خود جوما استفاده می‌کند.
 */
function ntf_api_csrf_ok() {
    $token = '';
    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $token = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
    } elseif (!empty($_POST['_csrf'])) {
        $token = (string) $_POST['_csrf'];
    } elseif (!empty($_POST['csrf'])) {
        $token = (string) $_POST['csrf'];
    }
    if ($token === '') return false;

    $sess = isset($_SESSION['csrf']) ? (string) $_SESSION['csrf'] : '';
    if ($sess === '') return false;

    return hash_equals($sess, $token);
}
