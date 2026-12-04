<?php
session_start();
require_once __DIR__ . '/db_connect.php';

// Shared database state endpoint for Rider and Driver dashboards.
if (isset($_GET['action']) && $_GET['action'] === 'state') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if (!isset($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['rider', 'driver'], true)) {
        http_response_code(401); echo json_encode(['ok'=>false, 'message'=>'Please log in again.']); exit;
    }
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS sabay_app_state (
            state_id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            state_json LONGTEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $payload = json_decode(file_get_contents('php://input'), true);
            if (!is_array($payload) || !isset($payload['state']) || !is_array($payload['state'])) {
                http_response_code(400); echo json_encode(['ok'=>false, 'message'=>'Invalid state data.']); exit;
            }
            $conn->begin_transaction();
            $conn->query("INSERT IGNORE INTO sabay_app_state (state_id, state_json) VALUES (1, '{}')");
            $result = $conn->query("SELECT state_json FROM sabay_app_state WHERE state_id=1 FOR UPDATE");
            if (!$result) throw new RuntimeException('Unable to load shared state.');
            $row = $result->fetch_assoc();
            $current = json_decode($row['state_json'] ?? '{}', true);
            if (!is_array($current)) $current = [];
            $incoming = $payload['state'];
            // Merge messages without duplicates and honor delete tombstones from either session.
            $oldMessages = is_array($current['messages'] ?? null) ? $current['messages'] : [];
            $newMessages = is_array($incoming['messages'] ?? null) ? $incoming['messages'] : [];
            $deletedIds = array_values(array_unique(array_map('strval', array_merge(
                is_array($current['deleted_message_ids'] ?? null) ? $current['deleted_message_ids'] : [],
                is_array($incoming['deleted_message_ids'] ?? null) ? $incoming['deleted_message_ids'] : []
            ))));
            $incoming['deleted_message_ids'] = $deletedIds;
            // Keep chat and notification deletions durable across rider/driver saves.
            foreach (['deleted_conversation_ids', 'deleted_notification_ids'] as $deleteKey) {
                $currentIds = is_array($current[$deleteKey] ?? null) ? $current[$deleteKey] : [];
                $incomingIds = is_array($incoming[$deleteKey] ?? null) ? $incoming[$deleteKey] : [];
                $incoming[$deleteKey] = array_values(array_unique(array_map('strval', array_merge($currentIds, $incomingIds))));
            }
            $messageMap = [];
            foreach (array_merge($oldMessages, $newMessages) as $message) {
                if (!is_array($message)) continue;
                $messageKey = !empty($message['message_id'])
                    ? (string)$message['message_id']
                    : 'legacy-' . (string)($message['id'] ?? '') . '-' . (string)($message['from'] ?? '') . '-' . (string)($message['date'] ?? '');
                if ($messageKey === 'legacy---' || in_array($messageKey, $deletedIds, true)) continue;
                $messageMap[$messageKey] = $message;
            }
            $incoming['messages'] = array_values($messageMap);
            usort($incoming['messages'], function ($a, $b) {
                return strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? ''));
            });
            // Merge bookings by ID so an older browser cannot downgrade an accepted/ongoing ride.
            $oldBookings = is_array($current['bookings'] ?? null) ? $current['bookings'] : [];
            $newBookings = is_array($incoming['bookings'] ?? null) ? $incoming['bookings'] : [];
            $merged = [];
            foreach ($oldBookings as $b) if (is_array($b) && isset($b['id'])) $merged[(string)$b['id']] = $b;
            $rank = ['Pending'=>1, 'Accepted'=>2, 'Ongoing'=>3, 'Completed'=>4, 'Cancelled'=>5];
            foreach ($newBookings as $b) {
                if (!is_array($b) || !isset($b['id'])) continue;
                $k = (string)$b['id'];
                if (!isset($merged[$k])) { $merged[$k] = $b; continue; }
                $old = $merged[$k]; $oldStatus = $old['status'] ?? 'Pending'; $newStatus = $b['status'] ?? $oldStatus;
                $oldRank = $rank[$oldStatus] ?? 0; $newRank = $rank[$newStatus] ?? 0;
                // Only a driver-issued release marker may move an accepted ride back to Pending.
                $explicitRelease = $newStatus === 'Pending'
                    && isset($b['released_at'])
                    && (int)$b['released_at'] > (int)($old['released_at'] ?? 0);
                if ($explicitRelease) {
                    $merged[$k] = array_merge($old, $b);
                    $merged[$k]['status'] = 'Pending';
                    unset(
                        $merged[$k]['driver'], $merged[$k]['driver_id'], $merged[$k]['driver_name'],
                        $merged[$k]['driver_plate'], $merged[$k]['driver_phone'],
                        $merged[$k]['since'], $merged[$k]['navSent']
                    );
                } else {
                    if ($newRank >= $oldRank) $merged[$k] = array_merge($old, $b);
                    else $merged[$k] = array_merge($b, $old);
                    // Do not let an ordinary stale Pending snapshot erase an assigned driver.
                    if ($oldRank >= 2 && $newRank < 2) {
                        $merged[$k]['driver'] = $old['driver'] ?? null;
                        $merged[$k]['driver_id'] = $old['driver_id'] ?? null;
                        $merged[$k]['driver_name'] = $old['driver_name'] ?? null;
                        $merged[$k]['driver_plate'] = $old['driver_plate'] ?? null;
                        $merged[$k]['driver_phone'] = $old['driver_phone'] ?? null;
                    }
                }
            }
            $incoming['bookings'] = array_values($merged);
            foreach ($incoming as $key => $value) {
                if ($key !== 'bookings') $current[$key] = $value;
            }
            $current['bookings'] = $incoming['bookings'];
            $json = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) throw new RuntimeException('Unable to encode state.');
            $stmt = $conn->prepare("UPDATE sabay_app_state SET state_json=? WHERE state_id=1");
            if (!$stmt) throw new RuntimeException('Unable to prepare save query.');
            $stmt->bind_param('s', $json);
            if (!$stmt->execute()) throw new RuntimeException('Unable to save state.');
            $stmt->close(); $conn->commit();
            echo json_encode(['ok'=>true]); exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $result = $conn->query("SELECT state_json FROM sabay_app_state WHERE state_id=1 LIMIT 1");
            if (!$result) throw new RuntimeException('Unable to load state.');
            $row = $result->fetch_assoc(); $state = $row ? json_decode($row['state_json'], true) : null;
            echo json_encode(['ok'=>true, 'state'=>is_array($state) ? $state : null]); exit;
        }
        http_response_code(405); echo json_encode(['ok'=>false, 'message'=>'Method not allowed.']); exit;
    } catch (Throwable $e) {
        if ($conn->errno === 0) { /* no-op */ }
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        http_response_code(500); echo json_encode(['ok'=>false, 'message'=>'Database operation failed. Check db_connect.php and the sabay_db database.']); exit;
    }
}

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'rider') {
    header('Location: index.php'); exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#1597E5">
<title>Sabay | Ride · Book · Go</title>
<link rel="icon" type="image/png" id="favicon">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.js"></script>
<script src="js/lp-map.js"></script>

<style>
/* ==========================================================================
   SABAY · Rider Dashboard
   1. Tokens & base      5. Messages & chat      9. Tabs & splash
   2. Layout & header    6. Payments & receipts  10. Map
   3. Booking & rides    7. Profile              11. Print & motion
   4. Lists & status     8. Buttons & toast
   ========================================================================== */

/* ---------- 1. Tokens & base ---------- */
:root {
  --blue: #1597E5;
  --blue-dark: #0A6FB8;
  --sky: #5BC4FF;
  --pale: #EAF6FF;
  --mist: #F5FAFF;
  --ink: #0C2D48;
  --muted: #6B8499;
  --line: #DCEBF7;
  --ok: #12805C;
  --warn: #9A6200;
  --bad: #B42318;
}

* {
  margin: 0;
  padding: 0;
  box-sizing: border-box;
  font-family: "Figtree", system-ui, Arial, sans-serif;
  -webkit-tap-highlight-color: transparent;
}

html, body { height: 100%; }
body { background: #CFE8FA; color: var(--ink); line-height: 1.45; }
a { color: inherit; text-decoration: none; }
:focus-visible { outline: 3px solid var(--sky); outline-offset: 2px; }
input::placeholder, textarea::placeholder { color: #93AABD; }

/* ---------- 2. Layout & header ---------- */
.app {
  max-width: 480px;
  min-height: 100%;
  margin: 0 auto;
  background: var(--mist);
  position: relative;
  box-shadow: 0 0 60px -20px rgba(10, 111, 184, .4);
}

.view { display: none; padding: 0 18px calc(96px + env(safe-area-inset-bottom, 0px)); }
.view.on { display: block; }

.title {
  padding: calc(22px + env(safe-area-inset-top, 0px)) 2px 14px;
  font-size: 26px;
  font-weight: 800;
  display: flex;
  align-items: center;
  gap: 10px;
}

.back {
  width: 36px;
  height: 36px;
  border-radius: 12px;
  background: #fff;
  border: 1px solid var(--line);
  display: grid;
  place-items: center;
  font-size: 20px;
  color: var(--blue-dark);
}

.sec { display: flex; justify-content: space-between; align-items: baseline; margin: 24px 2px 10px; }
.sec h3 { font-size: 17px; font-weight: 800; }
.sec a { color: var(--blue-dark); font-weight: 700; font-size: 14px; }

.panel {
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 20px;
  padding: 18px;
  margin-bottom: 14px;
}

.avatar {
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: rgba(255, 255, 255, .22);
  display: grid;
  place-items: center;
  font-weight: 800;
  font-size: 18px;
}

/* Home hero (logo is small and circular) */
#v-home { padding-top: 0; }

.hero {
  margin: 0 -18px;
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 180px;
  padding: calc(20px + env(safe-area-inset-top, 0px)) 14px 20px 20px;
  background: linear-gradient(170deg, var(--blue-dark), var(--blue));
  color: #fff;
}

.hero > div { flex: 1; }
.hero h1 { font-size: 21px; margin-bottom: 8px; }
.hero p { font-size: 15px; }
.hero small { display: block; margin-top: 10px; color: #DDF2FF; }

.hero img {
  width: 84px;
  height: 84px;
  flex: none;
  margin-right: 26px; /* raise to move the logo further left */
  object-fit: contain;
  background: #fff;
  border-radius: 50%;
  padding: 10px;
  box-shadow: 0 6px 16px -8px rgba(12, 45, 72, .5);
}

/* ---------- 3. Booking & current ride ---------- */
.book {
  background: #fff;
  border-radius: 22px;
  padding: 18px;
  margin-top: -14px;
  position: relative;
  z-index: 2;
  scroll-margin-top: 12px;
  box-shadow: 0 16px 36px -18px rgba(10, 111, 184, .55);
}

.book h2 { font-size: 18px; font-weight: 800; margin-bottom: 12px; }
.book h2 em {
  float: right;
  font-style: normal;
  font-size: 13px;
  color: var(--blue-dark);
  background: var(--pale);
  padding: 4px 10px;
  border-radius: 99px;
}

.route { background: var(--mist); border: 1.5px solid var(--line); border-radius: 16px; padding: 2px 14px; }
.route:focus-within { border-color: var(--blue); }

.stop { display: flex; align-items: center; gap: 12px; }
.stop + .stop { border-top: 1px solid var(--line); }
.stop span { width: 12px; height: 12px; flex: none; border-radius: 50%; border: 3.5px solid var(--blue); background: #fff; }
.stop.end span { border-radius: 50% 50% 50% 0; transform: rotate(-45deg); background: var(--blue); border: 0; }
.stop input { flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; padding: 14px 0; font-size: 16px; color: var(--ink); }

.later { margin-top: 12px; }
.later summary { list-style: none; cursor: pointer; color: var(--blue-dark); font-weight: 700; font-size: 14px; padding: 6px 0; }
.later summary::-webkit-details-marker { display: none; }
.later .field-in { margin-top: 6px; }

.field-in {
  width: 100%;
  padding: 13px;
  border-radius: 14px;
  border: 1.5px solid var(--line);
  font-size: 16px;
  background: var(--mist);
  color: var(--ink);
}

.quick { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-top: 16px; }
.quick a {
  position: relative;
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 18px;
  padding: 14px 4px 11px;
  text-align: center;
  font-size: 12px;
  font-weight: 700;
  color: var(--blue-dark);
  transition: transform .1s, background .15s;
}
.quick a:active { transform: scale(.96); background: var(--pale); }
.quick b { display: block; font-size: 24px; margin-bottom: 4px; }
.quick b svg { width: 26px; height: 26px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

.steps { display: flex; margin: 2px 0 16px; }
.steps div { flex: 1; text-align: center; font-size: 12px; font-weight: 700; color: var(--muted); position: relative; }
.steps div::before { content: ""; display: block; width: 14px; height: 14px; border-radius: 50%; background: var(--line); margin: 0 auto 7px; position: relative; z-index: 1; }
.steps div::after { content: ""; position: absolute; top: 6px; left: -50%; width: 100%; height: 2px; background: var(--line); }
.steps div:first-child::after { display: none; }
.steps .done { color: var(--blue-dark); }
.steps .done::before, .steps .done::after { background: var(--blue); }

.leg { display: flex; gap: 12px; align-items: flex-start; margin-bottom: 10px; font-size: 15px; font-weight: 600; }
.leg i { width: 10px; height: 10px; border-radius: 50%; background: var(--blue); margin-top: 6px; flex: none; }
.leg i.pin { border-radius: 50% 50% 50% 0; transform: rotate(-45deg); }
.leg small { display: block; color: var(--muted); font-size: 12px; font-weight: 600; }

.drv { display: flex; align-items: center; gap: 12px; padding: 12px; border: 1px solid var(--line); border-radius: 16px; margin: 4px 0 12px; background: var(--mist); }
.drv .avatar { width: 48px; height: 48px; flex: none; background: var(--pale); color: var(--blue-dark); }
.drv .dn { flex: 1; min-width: 0; }
.drv .dn b { display: block; font-size: 16px; line-height: 1.25; }
.drv .dn small { display: block; color: var(--muted); font-size: 12.5px; font-weight: 600; }

.ic { width: 42px; height: 42px; flex: none; border-radius: 14px; background: #fff; border: 1px solid var(--line); color: var(--blue-dark); display: grid; place-items: center; }
.ic svg { width: 21px; height: 21px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; }
.ic:active { background: var(--pale); }

/* ---------- 4. Lists & status ---------- */
.empty { text-align: center; color: var(--muted); padding: 14px 4px; font-size: 15px; }

.trip { display: flex; justify-content: space-between; gap: 12px; padding: 14px 0; border-top: 1px solid var(--line); }
.trip:first-child { border-top: 0; }
.where { font-weight: 700; font-size: 15px; }
.where span { color: var(--muted); font-weight: 500; }
.meta { color: var(--muted); font-size: 12.5px; margin-top: 2px; }
.trip-side { text-align: right; flex: none; }
.fare { font-weight: 800; }

.status { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #FFF4D9; color: var(--warn); margin-top: 4px; }
.status.accepted { background: #E0F2FE; color: #0369A1; }
.status.ongoing { background: #DBEAFE; color: #1D4ED8; }
.status.completed, .status.paid { background: #DCFCE7; color: #15803D; }
.status.cancelled { background: #FEE2E2; color: var(--bad); }

.place { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; padding: 14px 0; border-top: 1px solid var(--line); }
.place:first-child { border-top: 0; }
.place b { display: block; }
.place span { color: var(--muted); font-size: 14px; word-break: break-word; }

.form-grid { display: grid; gap: 10px; }
form[hidden], .panel[hidden] { display: none; }

/* ---------- 5. Messages & chat ---------- */
#v-messages { background: #fff; min-height: 100vh; }
.msg-head { justify-content: space-between; }
.trash { border: 0; background: none; color: var(--ink); cursor: pointer; padding: 6px; display: grid; }
.trash svg { width: 28px; height: 28px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

.seg { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 10px; }
.seg button { border: 0; border-radius: 99px; padding: 14px; font-size: 16px; font-weight: 700; background: var(--pale); color: var(--blue-dark); cursor: pointer; }
.seg button.on { background: var(--ink); color: #fff; }

.item { display: flex; align-items: center; gap: 16px; width: 100%; padding: 16px 0; border: 0; background: none; color: var(--ink); text-align: left; cursor: pointer; }
.item > i { width: 56px; height: 56px; flex: none; border-radius: 50%; background: var(--pale); color: var(--blue-dark); display: grid; place-items: center; font-style: normal; font-weight: 800; font-size: 20px; }
.item > i svg { width: 28px; height: 28px; fill: currentColor; }
.item .txt { flex: 1; min-width: 0; display: grid; grid-template-columns: minmax(0, 1fr); gap: 5px; }
.item .top, .item .bottom { display: flex; justify-content: space-between; align-items: center; gap: 10px; }
.item b, .item .sub { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
.item b { font-size: 16px; font-weight: 600; }
.item time { font-size: 13px; flex: none; }
.item .sub { font-size: 15px; color: #44576A; }
.item.open b, .item.open .sub { white-space: normal; }
.dot { width: 14px; height: 14px; flex: none; border-radius: 50%; background: #EC2027; }
#chatList[hidden], #chatBox[hidden], #notifList[hidden] { display: none; }

.chat-with { display: flex; align-items: center; gap: 10px; padding-bottom: 12px; margin-bottom: 12px; border-bottom: 1px solid var(--line); font-weight: 700; }
.chat-with .avatar { width: 38px; height: 38px; font-size: 16px; background: var(--pale); color: var(--blue-dark); }
.chat-with small { display: block; color: var(--muted); font-size: 12px; font-weight: 600; }

.chat { display: flex; flex-direction: column; gap: 8px; max-height: 52vh; overflow-y: auto; margin-bottom: 14px; padding: 2px; }
.bubble { max-width: 82%; padding: 10px 14px; border-radius: 18px 18px 18px 6px; font-size: 15px; word-break: break-word; background: var(--pale); align-self: flex-start; }
.bubble.me { align-self: flex-end; background: var(--blue); color: #fff; border-radius: 18px 18px 6px 18px; }
.bubble small { display: block; font-size: 11px; opacity: .75; margin-top: 3px; }

.compose { display: flex; gap: 8px; }
.compose textarea { flex: 1; resize: none; height: 48px; padding: 12px 14px; border-radius: 14px; border: 1.5px solid var(--line); font-size: 16px; background: var(--mist); color: var(--ink); }
.compose .btn { padding: 0 18px; }

/* ---------- 6. Payments & receipts ---------- */
.pay-row { padding: 14px 0; border-top: 1px solid var(--line); }
.pay-row:first-child { border-top: 0; }
.pay-form { display: flex; gap: 8px; margin-top: 10px; }
.pay-form select { flex: 1; padding: 11px; border-radius: 12px; border: 1.5px solid var(--line); font-size: 15px; background: var(--mist); color: var(--ink); }
.pay-form .mini { margin: 0; }

.receipt { border: 2px dashed var(--line); border-radius: 18px; padding: 20px; background: #fff; }
.receipt h3 { text-align: center; font-size: 20px; color: var(--blue-dark); }
.receipt .rlogo { display: block; width: 180px; margin: 0 auto 8px; }
.receipt .no { text-align: center; color: var(--muted); font-size: 13px; margin-bottom: 14px; }
.receipt .line { display: flex; justify-content: space-between; gap: 14px; padding: 9px 0; border-top: 1px solid var(--line); font-size: 14px; }
.receipt .line span:first-child { color: var(--muted); }
.receipt .line span:last-child { font-weight: 700; text-align: right; word-break: break-word; }
.receipt .total { font-size: 18px; }

/* ---------- 7. Profile ---------- */
.me { display: flex; align-items: center; gap: 14px; margin-bottom: 14px; }
.me .avatar { width: 58px; height: 58px; font-size: 24px; background: var(--pale); color: var(--blue-dark); }
.me b { font-size: 19px; display: block; }
.me span { color: var(--muted); font-size: 14px; }
.js-initial { background-size: cover; background-position: center; }

.avpick { position: relative; border: 0; background: none; padding: 0; cursor: pointer; flex: none; border-radius: 50%; }
.avpick .cam { position: absolute; right: -3px; bottom: -3px; width: 26px; height: 26px; border-radius: 50%; background: var(--blue); display: grid; place-items: center; font-size: 13px; border: 2px solid #fff; }
.avpick .cam svg { width: 14px; height: 14px; fill: none; stroke: #fff; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }

.field { padding: 13px 0; border-top: 1px solid var(--line); }
.field small { display: block; color: var(--muted); font-size: 12.5px; font-weight: 600; }
.field div { font-weight: 600; word-break: break-word; }

.lbl { display: block; font-size: 12.5px; font-weight: 700; color: var(--muted); margin-bottom: 4px; }
.lbl .field-in { margin-top: 4px; color: var(--ink); font-weight: 600; }
.hint { font-size: 12px; color: var(--muted); font-weight: 500; }

.menu a, .menu button { display: flex; justify-content: space-between; width: 100%; padding: 15px 2px; border: 0; border-top: 1px solid var(--line); background: none; font-weight: 700; font-size: 16px; color: var(--ink); cursor: pointer; text-align: left; }
.menu a:first-child { border-top: 0; }
.menu .bad { color: var(--bad); }

/* ---------- 8. Buttons & toast ---------- */
.go, .btn { padding: 15px; border: 0; border-radius: 15px; background: var(--blue); color: #fff; font-weight: 800; font-size: 16px; cursor: pointer; transition: transform .1s, background .15s; }
.go { width: 100%; margin-top: 12px; font-size: 17px; }
.go:active, .btn:active { transform: scale(.98); background: var(--blue-dark); }

.cancel { width: 100%; margin-top: 8px; border: 1.5px solid var(--line); background: #fff; color: var(--bad); padding: 12px; border-radius: 14px; font-weight: 700; font-size: 15px; cursor: pointer; }

.mini { margin-top: 8px; border: 1.5px solid var(--line); background: #fff; color: var(--blue-dark); padding: 6px 12px; border-radius: 10px; font-weight: 700; font-size: 12.5px; cursor: pointer; }
.mini:active { background: var(--pale); }
.mini.danger { color: var(--bad); }
.mini.solid { background: var(--blue); border-color: var(--blue); color: #fff; }
.mini[hidden] { display: none; }
.mini.cancel-map { background: var(--bad); border-color: var(--bad); color: #fff; white-space: nowrap; padding: 10px 14px; }
.mini svg { width: 14px; height: 14px; vertical-align: -2px; margin-right: 5px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.row-actions { display: flex; gap: 8px; flex-wrap: wrap; }

.toast {
  position: fixed;
  top: calc(12px + env(safe-area-inset-top, 0px));
  left: 50%;
  transform: translateX(-50%);
  width: calc(100% - 28px);
  max-width: 452px;
  z-index: 60;
  padding: 13px 16px;
  border-radius: 14px;
  font-weight: 700;
  font-size: 14px;
  background: #E7F6EF;
  color: var(--ok);
  box-shadow: 0 10px 30px -10px rgba(12, 45, 72, .45);
  cursor: pointer;
  transition: opacity .35s;
}
.toast.error { background: #FDECEA; color: var(--bad); }
.toast[hidden] { display: none; }

/* ---------- 9. Tabs & splash ---------- */
.tabs {
  position: fixed;
  left: 50%;
  transform: translateX(-50%);
  bottom: 0;
  width: 100%;
  max-width: 480px;
  background: #fff;
  border-top: 1px solid var(--line);
  display: flex;
  padding: 6px 8px calc(6px + env(safe-area-inset-bottom, 0px));
  z-index: 10;
}
.tabs a { flex: 1; text-align: center; font-size: 12px; font-weight: 700; color: var(--muted); padding: 6px 0; border-radius: 14px; }
.tabs a b { display: block; font-size: 21px; line-height: 1.2; }
.tabs a b svg { width: 24px; height: 24px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linejoin: round; vertical-align: middle; }
.tabs a.on { color: var(--ink); }
.tabs a.on b { background: var(--pale); color: var(--blue-dark); border-radius: 12px; margin: 0 18px 2px; }

.splash { position: fixed; inset: 0; z-index: 50; background: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 28px; padding: 28px; transition: opacity .4s, visibility .4s; }
.splash img { width: 100%; max-width: 400px; }
.splash .btn { width: 100%; max-width: 320px; }
.splash.off { opacity: 0; visibility: hidden; }

.brand { background: #fff; border-radius: 18px; padding: 8px 14px; margin-bottom: 16px; display: flex; justify-content: center; }
.brand img { width: 190px; max-width: 100%; display: block; }

/* ---------- 10. Map ---------- */
#map { height: 100%; position: relative; z-index: 0; background: var(--pale); display: grid; place-items: center; color: var(--muted); font-size: 13px; overflow: hidden; }

.stage { position: relative; margin: 0 -18px; height: calc(100vh - 320px); height: calc(100dvh - 320px); min-height: 300px; }

.map-bar { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 10px; }
.map-bar small { color: var(--muted); }
.map-bar div { display: flex; gap: 6px; }
.map-bar .mini { margin: 0; }
.stage .map-bar { position: absolute; z-index: 1; left: 12px; right: 12px; bottom: 26px; margin: 0; background: #fff; padding: 8px 12px; border-radius: 14px; }

.services { position: absolute; z-index: 1; top: 14px; left: 14px; display: flex; gap: 18px; background: rgba(255, 255, 255, .94); padding: 14px 18px 10px; border-radius: 20px; box-shadow: 0 10px 26px -14px rgba(12, 45, 72, .5); }
.services button { border: 0; background: none; color: var(--ink); font-size: 14px; font-weight: 600; cursor: pointer; }
.services i { display: grid; place-items: center; width: 64px; height: 64px; border-radius: 50%; background: var(--pale); margin-bottom: 8px; }
.services svg { width: 46px; height: 46px; }

/* ---------- 11. Print & motion ---------- */
@media print {
  .splash, .tabs, .title, .mini, .noprint, .toast { display: none !important; }
  .app { box-shadow: none; }
  .view { display: none !important; }
  #v-receipts { display: block !important; }
  body { background: #fff; }
}

@media (prefers-reduced-motion: reduce) {
  * { transition: none !important; }
}

/* ---------- Shared Rider/Driver visual theme ---------- */
:root { --blue:#1597E5; --blue-dark:#0A6FB8; --pale:#E8F4FD; --mist:#F5FAFF; --line:#DCEBF7; --ink:#0C2D48; }
.btn, .mini.solid { background:linear-gradient(145deg,#1597E5,#5BC4FF); color:#fff; border:0; border-radius:16px; font-weight:800; }
.btn { padding:14px 16px; font-size:15px; }
.btn:active { transform:scale(.97); }
.btn.ghost, .btn.line { background:#fff; color:#0C2D48; border:1.5px solid #DCEBF7; }
.btn.ok { background:linear-gradient(145deg,#0E8F5A,#12A86B); color:#fff; }
.mini { border-radius:12px; font-weight:700; }
.mini.solid { border-color:transparent; }
#v-messages { background:#fff; min-height:100vh; min-height:100dvh; padding-bottom:110px; }
#v-messages .mhead { display:flex; justify-content:space-between; align-items:center; padding:calc(30px + env(safe-area-inset-top,0px)) 20px 6px; }
#v-messages .mhead h1 { font-size:30px; font-weight:800; letter-spacing:-.01em; }
#v-messages .trash { width:44px; height:44px; border:0; background:none; color:var(--ink); display:grid; place-items:center; cursor:pointer; border-radius:14px; }
#v-messages .trash svg { width:28px; height:28px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
#v-messages .seg { display:flex; gap:14px; padding:14px 20px 10px; margin:0; }
#v-messages .seg button { flex:1; height:50px; border:0; border-radius:999px; background:#E8F4FD; color:#0A6FB8; font-weight:700; font-size:16px; cursor:pointer; }
#v-messages .seg button.on { background:#0C2D48; color:#fff; }
#chatList, #notifList { padding:10px 14px calc(120px + env(safe-area-inset-bottom,0px)); }
#chatList .item, #notifList .item { display:flex; align-items:center; gap:14px; width:100%; padding:14px 6px; border:0; border-radius:18px; background:none; color:#0C2D48; text-align:left; cursor:pointer; }
#chatList .item:active, #notifList .item:active { background:#F5FAFF; }
#chatList .item > i, #notifList .item > i { width:56px; height:56px; flex:none; border-radius:50%; background:#E6F4FD; color:#0A6FB8; display:grid; place-items:center; font-style:normal; font-weight:800; font-size:20px; }
#chatList .item > i svg, #notifList .item > i svg { width:26px; height:26px; fill:currentColor; }
#chatList .item .txt, #notifList .item .txt { flex:1; min-width:0; display:grid; gap:4px; }
#chatList .item .top, #notifList .item .top, #notifList .item .bottom { display:flex; align-items:center; justify-content:space-between; gap:10px; }
#chatList .item b, #notifList .item b { font-size:16px; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
#chatList .item time, #notifList .item time { font-size:13px; flex:none; }
#chatList .item .sub, #notifList .item .sub { color:#6B8499; font-size:15px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
#chatBox[hidden], #chatList[hidden], #notifList[hidden] { display:none; }
.inbox-row{display:flex;align-items:center;gap:8px;width:100%;padding:8px 2px;border-bottom:1px solid #edf3f8}
.inbox-row .item{flex:1;min-width:0;padding:10px 6px}
.item-delete{display:inline-flex!important;align-items:center;justify-content:center;min-width:66px;min-height:38px;border:1px solid #fecaca;border-radius:10px;background:#fff0f0;color:#b91c1c;padding:8px 10px;font-size:12px;font-weight:800;cursor:pointer;flex:none;position:relative;z-index:2;pointer-events:auto}
.item-delete:active{background:#ffdede;transform:scale(.97)}
.rider-chat-panel { background:#fff; border:0; border-radius:0; padding:0; margin:0; }
.rider-chat-head { display:flex; align-items:center; gap:12px; padding:14px; border-bottom:1px solid #DCEBF7; position:sticky; top:0; background:#fff; z-index:3; }
.rider-chat-head .back { flex:none; border:0; cursor:pointer; font-size:30px; }
.rider-chat-head .chat-with { flex:1; margin:0; padding:0; border:0; min-width:0; }
.rider-chat-head .chat-with .avatar { width:44px; height:44px; border-radius:50%; }
#chatBox .chat { display:flex; flex-direction:column; gap:8px; overflow-y:auto; padding:16px 14px; min-height:calc(100dvh - 270px); max-height:none; margin:0; }
#chatBox .bubble { max-width:82%; padding:10px 14px; border-radius:18px 18px 18px 6px; font-size:15px; word-break:break-word; background:#EAF3FA; align-self:flex-start; }
#chatBox .bubble.me { align-self:flex-end; background:#1597E5; color:#fff; border-radius:18px 18px 6px 18px; }
#chatBox .bubble small { display:block; font-size:11px; opacity:.75; margin-top:3px; }
#chatBox .compose { display:flex; gap:8px; position:sticky; bottom:calc(92px + env(safe-area-inset-bottom,0px)); padding:10px 14px; background:#fff; border-top:1px solid #DCEBF7; }
#chatBox .compose textarea { flex:1; resize:none; height:50px; padding:13px 14px; border-radius:16px; border:1.5px solid #DCEBF7; font-size:16px; background:#F5FAFF; color:#0C2D48; }
#chatBox .compose .btn { padding:0 20px; }
#chatBox .cpad { height:100px; }

</style>
</head>

<body>
<div class="app">
  <img class="js-logo" id="logo" alt="Sabay" src="sabay_logo.png" hidden>
  <div class="toast" id="toast" role="status" hidden></div>
  <input type="file" id="photoIn" accept="image/*" hidden>

  <!-- HOME -->
  <section class="view on" id="v-home" aria-label="Home">
    <header class="hero">
      <div>
        <h1>Welcome to Sabay</h1>
        <p>Wherever you’re going, let’s get you there</p>
        <small><span id="greet"></span>, <span class="js-first"></span></small>
      </div>
      <img class="js-logo" alt="Sabay">
    </header>

    <div class="stage">
      <div id="map" aria-label="Map"></div>
      <div class="map-bar">
        <small id="mapHint">Tap the map to set pickup.</small>
        <div>
          <button type="button" class="mini" id="locate">My location</button>
          <button type="button" class="mini" id="clearMap">Clear</button>
          <button type="button" class="mini cancel-map" id="mapCancel" data-act="cancel" hidden>Cancel ride</button>
        </div>
      </div>
    </div>

    <form class="book" id="bookForm" novalidate>
      <h2>Where to?</h2>
      <div class="route">
        <label class="stop"><span></span><input type="text" id="pickup" placeholder="Pickup location" maxlength="255" aria-label="Pickup location" autocomplete="off"></label>
        <label class="stop end"><span></span><input type="text" id="destination" placeholder="Destination" maxlength="255" aria-label="Destination" autocomplete="off"></label>
      </div>
      <label class="payment-choice" style="display:block;margin:12px 0 14px;font-size:13px;font-weight:700;color:var(--muted)">
        Payment method
        <select class="field-in" id="bookingPaymentMethod" aria-label="Choose payment method" required style="display:block;width:100%;margin-top:6px">
          <option value="">Choose how you want to pay</option>
          <option value="Cash">Cash</option>
          <option value="GCash">GCash</option>
          <option value="Maya">Maya</option>
        </select>
      </label>
      <details class="later">
        <summary>Ride later</summary>
        <input class="field-in" type="datetime-local" id="schedule" aria-label="Scheduled time">
      </details>
      <button class="go" type="submit">Book a ride</button>
    </form>

    <nav class="quick" aria-label="Shortcuts">
      <a href="#places"><b><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg></b>Saved places</a>
      <a href="#receipts"><b><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 8h6M9 12h6"/></svg></b>Receipts</a>
    </nav>

    <div class="sec"><h3>Current ride</h3></div>
    <div class="panel" id="active" aria-live="polite"></div>
    <div class="sec"><h3>Recent trips</h3><a href="#trips">See all</a></div>
    <div class="panel" id="recent"></div>
  </section>

  <!-- TRIPS -->
  <section class="view" id="v-trips" aria-label="Trips">
    <h1 class="title">Activity</h1>
    <div class="panel" id="allTrips"></div>
  </section>

  <!-- SAVED PLACES -->
  <section class="view" id="v-places" aria-label="Saved places">
    <h1 class="title"><a class="back" href="#home" aria-label="Back">‹</a>Saved places</h1>
    <form class="panel form-grid" id="placeForm" novalidate>
      <input class="field-in" type="text" id="placeLabel" placeholder="Name (Home, School, Work)" maxlength="50">
      <input class="field-in" type="text" id="placeAddr" placeholder="Address or landmark" maxlength="255">
      <button class="btn" type="submit">Save place</button>
    </form>
    <div class="panel" id="placeList"></div>
  </section>

  <!-- MESSAGES -->
  <section class="view" id="v-messages" aria-label="Messages">
    <div class="mhead">
      <h1>Messages</h1>
      <button type="button" class="trash" data-act="trash" aria-label="Delete all messages">
        <svg viewBox="0 0 24 24"><path d="M4 6h16M9 6V3h6v3M6 6v13a2 2 0 002 2h8a2 2 0 002-2V6M10 10v7M14 10v7"/></svg>
      </button>
    </div>
    <div class="seg" role="tablist" aria-label="Message sections">
      <button type="button" role="tab" data-act="msgtab" data-v="chats" class="on">Chats</button>
      <button type="button" role="tab" data-act="msgtab" data-v="notifs">Notifications</button>
    </div>
    <div id="chatList"></div>
    <div class="rider-chat-panel" id="chatBox">
      <div class="rider-chat-head">
        <button type="button" class="back" data-act="closechat" aria-label="Back to chats">‹</button>
        <div class="chat-with" id="chatWith"></div>
      </div>
      <div class="chat" id="chat"></div>
      <form class="compose" id="chatForm">
        <textarea id="chatText" placeholder="Type a message" maxlength="500" aria-label="Message"></textarea>
        <button class="btn" type="submit">Send</button>
      </form>
      <div class="cpad"></div>
    </div>
    <div id="notifList"></div>
  </section>

  <!-- PAYMENTS -->
  <section class="view" id="v-payments" aria-label="Payments">
    <h1 class="title"><a class="back" href="#home" aria-label="Back">‹</a>Payments</h1>
    <div class="sec" style="margin-top:0"><h3>To pay</h3></div>
    <div class="panel" id="toPay"></div>
    <div class="sec"><h3>Payment history</h3></div>
    <div class="panel" id="payHistory"></div>
  </section>

  <!-- RECEIPTS -->
  <section class="view" id="v-receipts" aria-label="Receipts">
    <h1 class="title"><a class="back" href="#home" aria-label="Back">‹</a>Receipts</h1>
    <div id="receiptView"></div>
    <div class="panel noprint" id="receiptList"></div>
  </section>

  <!-- PROFILE -->
  <section class="view" id="v-profile" aria-label="Profile">
    <h1 class="title">Account</h1>

    <div class="panel" id="profileView">
      <div class="me">
        <button type="button" class="avpick" data-act="pickphoto" aria-label="Change profile photo">
          <div class="avatar js-initial"></div>
          <span class="cam"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg></span>
        </button>
        <div><b id="p-name"></b><span id="p-username"></span></div>
      </div>
      <div class="row-actions" style="margin-bottom:12px">
        <button type="button" class="mini" style="margin-top:0" data-act="pickphoto">Choose from gallery</button>
        <button type="button" class="mini danger js-rm" style="margin-top:0" data-act="rmphoto" hidden>Remove photo</button>
      </div>
      <div class="field"><small>Email</small><div id="p-email"></div></div>
      <div class="field"><small>Mobile number</small><div id="p-contact"></div></div>
      <button type="button" class="btn" style="width:100%;margin-top:6px" data-act="editprofile">Edit profile</button>
    </div>

    <form class="panel form-grid" id="profileForm" novalidate hidden>
      <h3 style="font-size:18px;font-weight:800">Edit profile</h3>
      <div class="me" style="margin-bottom:0">
        <button type="button" class="avpick" data-act="pickphoto" aria-label="Change profile photo">
          <div class="avatar js-initial"></div>
          <span class="cam"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg></span>
        </button>
        <div><span>Tap the photo to pick one from your gallery.</span></div>
      </div>
      <div class="row-actions" style="margin-bottom:12px">
        <button type="button" class="mini" style="margin-top:0" data-act="pickphoto">Choose from gallery</button>
        <button type="button" class="mini danger js-rm" style="margin-top:0" data-act="rmphoto" hidden>Remove photo</button>
      </div>
      <label class="lbl">Full name<input class="field-in" type="text" id="f-name" maxlength="60" autocomplete="name" placeholder="Juan Dela Cruz"></label>
      <label class="lbl">Username<input class="field-in" type="text" id="f-username" maxlength="20" autocapitalize="none" autocomplete="username" placeholder="juandc"><span class="hint">3–20 letters, numbers, . or _</span></label>
      <label class="lbl">Email<input class="field-in" type="email" id="f-email" maxlength="100" autocomplete="email" placeholder="juan@example.com"></label>
      <label class="lbl">Mobile number<input class="field-in" type="tel" id="f-contact" maxlength="16" autocomplete="tel" placeholder="0917 123 4567"><span class="hint">Your driver can call this number during a ride.</span></label>
      <div class="row-actions">
        <button class="btn" type="submit" style="flex:1">Save changes</button>
        <button class="btn" type="button" style="flex:1;background:var(--pale);color:var(--blue-dark)" data-act="cancelprofile">Cancel</button>
      </div>
    </form>

    <div class="panel menu" style="padding-top:4px;padding-bottom:4px">
      <a href="#places">Saved places <span>›</span></a>
      <a href="#payments">Payments <span>›</span></a>
      <a href="#receipts">Receipts <span>›</span></a>
      <a href="logout.php">Log out <span>›</span></a>
      <button type="button" data-act="reset">Reset demo data <span>›</span></button>
      <button type="button" class="bad" data-act="logout">Log out <span>›</span></button>
    </div>
  </section>

  <!-- BOTTOM NAVIGATION -->
  <nav class="tabs" aria-label="Main">
    <a href="#home" data-tab="home" class="on"><b><svg viewBox="0 0 24 24"><path d="M4 11l8-7 8 7v9h-5v-5H9v5H4z"/></svg></b>Home</a>
    <a href="#trips" data-tab="trips"><b><svg viewBox="0 0 24 24"><path d="M12 21H5V3h13v7M8 8h7M8 12h4"/><circle cx="17" cy="17" r="4"/><path d="M17 15v2h2"/></svg></b>Activity</a>
    <a href="#messages" data-tab="messages"><b><svg viewBox="0 0 24 24"><path d="M4 4h16v13H10l-5 4v-4H4zM8 9h8M8 13h5"/></svg></b>Messages</a>
    <a href="#profile" data-tab="profile"><b><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6.5 18c2-4 9-4 11 0"/></svg></b>Account</a>
  </nav>
</div>

<script>
window.SABAY_USER = <?= json_encode(['id'=>(int)$_SESSION['user_id'],'full_name'=>$_SESSION['user_name'] ?? '', 'email'=>$_SESSION['user_email'] ?? '', 'phone'=>$_SESSION['user_phone'] ?? '', 'role'=>$_SESSION['user_role']], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
</script>
<script>
/* ==========================================================================
   SABAY · Rider Dashboard logic
   1. State & storage   4. Rendering          7. Navigation
   2. Helpers           5. Forms              8. Map (Leaflet)
   3. Driver sync/ETA   6. Button actions
   ========================================================================== */

/* ---------- 1. State & storage ---------- */
const PKEY = "sabay_rider_profile";
const KEY = "sabay_app_v1";
const LOGIN_PAGE = "index.php"; /* change to your login page's file name */

const user = {
  full_name: window.SABAY_USER?.full_name || "Rider",
  username: "",
  email: window.SABAY_USER?.email || "",
  contact_number: window.SABAY_USER?.phone || ""
};
try { Object.assign(user, JSON.parse(localStorage.getItem(PKEY)) || {}); } catch (e) {}
const saveProfile = () => { try { localStorage.setItem(PKEY, JSON.stringify(user)); } catch (e) {} };

const ago = h => new Date(Date.now() - h * 36e5).toISOString();

const ICONS = {
  card: '<svg viewBox="0 0 24 24"><path d="M5 5h14a2 2 0 012 2v1H3V7a2 2 0 012-2zM3 11h18v6a2 2 0 01-2 2H5a2 2 0 01-2-2zm12 4v2h3v-2z"/></svg>',
  tag: '<svg viewBox="0 0 24 24"><path fill-rule="evenodd" d="M13 3h7a1 1 0 011 1v7l-10 10-8-8zm4 2.5a1.5 1.5 0 100 3 1.5 1.5 0 000-3z"/></svg>'
};

const IC = {
  phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>',
  chat: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H8l-5 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
  repeat: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/></svg>'
};

const seedNotifs = () => [
  ["card", "Alagaan natin ang isa't isa. ❤️", "A good ride always starts with kindness.", "2026-11-30"],
  ["tag", "Biyaheng mabilis, promos na mas sulit!", "Catch Big Time Promos sa Sabay today!", "2026-11-09"],
  ["tag", "Biyaheng mabilis, promos na mas sulit!", "Catch Big Time Promos sa Sabay today!", "2026-11-03"],
  ["card", "Alagaan natin ang isa't isa. ❤️", "A good ride always starts with kindness.", "2026-10-31"]
].map(([icon, title, text, date], i) => ({ id: i + 1, icon, title, text, date, read: false }));

const seed = () => ({
  notifs: seedNotifs(),
  bookings: [
    { id: 3, pickup: "Mamburao Public Market", dest: "Mamburao Town Plaza", date: ago(72), fare: 50, status: "Completed" },
    { id: 2, pickup: "Barangay Payompon", dest: "Mamburao District Hospital", date: ago(30), fare: 70, status: "Completed" }
  ],
  places: [{ id: 1, label: "Home", address: "Barangay Payompon, Mamburao" }],
  messages: [{ id: 1, from: "admin", text: "Welcome to Sabay! Message us any time.", date: ago(80) }],
  payments: [{ id: 1, bookingId: 3, amount: 50, method: "Cash", date: ago(71) }],
  receipts: {}
});

let S;
try { S = JSON.parse(localStorage.getItem(KEY)) || seed(); } catch (e) { S = seed(); }
S.notifs ??= seedNotifs();
S.deleted_message_ids ??= [];
S.deleted_conversation_ids ??= [];
S.deleted_notification_ids ??= [];

const save = () => {
  try { localStorage.setItem(KEY, JSON.stringify(S)); } catch (e) {}
  fetch(window.location.pathname + "?action=state", {
    method: "POST", headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ state: S })
  }).then(r => { if (!r.ok) throw new Error("save"); return r.json(); })
    .then(data => { if (!data.ok) throw new Error("save"); })
    .catch(() => toast("Could not save changes to the database. Check MySQL and db_connect.php.", true));
};
async function loadFromDatabase() {
  try {
    const r = await fetch(window.location.pathname + "?action=state", { cache: "no-store" });
    if (r.status === 401) { location.href = LOGIN_PAGE; return; }
    if (!r.ok) throw new Error("load");
    const data = await r.json();
    if (data.ok && data.state) {
      S = { ...seed(), ...data.state };
      S.notifs ??= seedNotifs();
      S.deleted_message_ids ??= [];
      S.deleted_conversation_ids ??= [];
      S.deleted_notification_ids ??= [];
      try { localStorage.setItem(KEY, JSON.stringify(S)); } catch (e) {}
      render();
    }
  } catch (e) { console.warn(e); }
}


/* UI state */
const STEP = { Pending: 1, Accepted: 2, Ongoing: 3 };
let msgTab = "notifs", chatOpen = false, openNotif = null, editing = false;
let ride = "MotoTaxi", viewReceipt = null, toastTimer;

/* ---------- 2. Helpers ---------- */
const $ = id => document.getElementById(id);
const esc = v => String(v).replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const peso = n => "₱" + Number(n).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmt = s => new Date(s).toLocaleString("en-PH", { month: "short", day: "numeric", hour: "numeric", minute: "2-digit" });
const day = s => new Date(s).toLocaleDateString("en-GB", { day: "numeric", month: "short" });

const nextId = arr => arr.reduce((m, x) => Math.max(m, x.id), 0) + 1;
const add = (arr, item) => arr.push({ id: nextId(arr), ...item, date: new Date().toISOString() });
const html = (id, list, row, none) => $(id).innerHTML = list.length ? list.map(row).join("") : `<p class="empty">${none}</p>`;
const where = b => `<div class="where">${esc(b.pickup)} <span>to</span> ${esc(b.dest)}</div>`;
const done = msg => { save(); render(); if (msg) toast(msg); };

const RIDER_ID = String(window.SABAY_USER?.id || "");
const riderOwnsBooking = b => String(b.rider_id ?? "") === RIDER_ID || (!b.rider_id && String(b.passenger || "") === String(user.full_name || ""));
const sorted = () => S.bookings.filter(riderOwnsBooking).slice().sort((a, b) => b.date.localeCompare(a.date));
const isActive = b => b.status in STEP;
const activeRide = () => sorted().find(isActive);
// The rider sees only the latest booking's chat. A new Pending booking must not
// keep displaying the previous completed ride's conversation.
const riderChatBooking = () => { const latest = sorted()[0]; return latest && ["Accepted", "Ongoing"].includes(latest.status) && driverInfo(latest) && !deletedConversation(conversationId(latest)) ? latest : null; }; // Chat is enabled only for the rider's latest accepted/ongoing assigned ride.
const conversationId = b => b ? `CONV-${b.id}-${b.rider_id || RIDER_ID || "rider"}-${b.driver_id || b.driver?.id || driverInfo(b)?.id || "driver"}` : "";
const deletedConversation = id => (S.deleted_conversation_ids || []).map(String).includes(String(id));
const visibleNotifications = () => {
  const deleted = new Set((S.deleted_notification_ids || []).map(String));
  return (S.notifs || []).filter(n => !deleted.has(String(n.id)));
};
const messageId = () => "MSG-" + Date.now().toString(36).toUpperCase() + "-" + Math.random().toString(36).slice(2, 9).toUpperCase();
const messageKey = m => String(m.message_id || `legacy-${m.id || ""}-${m.from || ""}-${m.date || ""}`);
const applyDeletedMessages = () => { const gone = new Set((S.deleted_message_ids || []).map(String)); S.messages = (S.messages || []).filter(m => !gone.has(messageKey(m))); };
applyDeletedMessages();
const paidIds = () => S.payments.map(p => p.bookingId);
const unpaid = () => sorted().filter(b => b.status === "Completed" && b.fare > 0 && !paidIds().includes(b.id));

function toast(text, error) {
  const t = $("toast");
  t.textContent = text;
  t.className = "toast" + (error ? " error" : "");
  t.hidden = false;
  t.style.opacity = 1;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.style.opacity = 0; setTimeout(() => t.hidden = true, 350); }, 3500);
}
$("toast").addEventListener("click", () => { $("toast").hidden = true; });

/* ---------- 3. Driver info, sync and ETA ---------- */
const dProf = () => { try { return JSON.parse(localStorage.getItem("sabay_driver_profile") || "null") || {}; } catch (e) { return {}; } };
const dPhoto = () => { try { return JSON.parse(localStorage.getItem("sabay_driver_profile") || "null")?.photo || ""; } catch (e) { return ""; } };
const dStyle = () => { const p = dPhoto(); return p ? ` style="background-image:url('${p}');background-size:cover;background-position:center;color:transparent"` : ""; };

const driverInfo = b => {
  if (!b) return null;
  const d = b.driver || {};
  const id = d.id ?? b.driver_id;
  const name = d.name || b.driver_name || "";
  const plate = d.plate || b.driver_plate || "";
  const phone = d.phone || b.driver_phone || "";
  return (name || id || plate || phone) ? { id, name: name || "Your Driver", plate, phone } : null;
};
const currentDriver = () => {
  const b = sorted().find(x => driverInfo(x) && isActive(x)) || sorted().find(x => driverInfo(x));
  return b ? driverInfo(b) : null;
};

function driverCard(a) {
  const d = driverInfo(a) || {}, phone = d.phone || "";
  const tel = phone.replace(/[\s\-()]/g, "");
  const ini = esc((d.name.replace(/^Kuya\s+/i, "")[0] || "D").toUpperCase());
  return `<div class="drv"><div class="avatar"${dStyle()}>${dPhoto() ? "" : ini}</div>
    <div class="dn"><small>Your driver</small><b>${esc(d.name)}</b><small>${d.plate ? esc(d.plate) : ""}${d.plate && phone ? " · " : ""}${esc(phone)}</small></div>
    ${tel ? `<a class="ic" href="tel:${esc(tel)}" aria-label="Call driver">${IC.phone}</a>` : ""}
    <a class="ic" href="#messages" data-act="gochat" aria-label="Message driver">${IC.chat}</a></div>`;
}

/* Pull real driver updates from the shared browser storage */
function syncDriverUpdates() {
  try {
    const latest = JSON.parse(localStorage.getItem(KEY));
    if (!latest || !Array.isArray(latest.bookings)) return;
    const snap = o => JSON.stringify([o.bookings, o.messages, o.payments, o.notifs]);
    const before = snap(S);
    latest.notifs ??= S.notifs;
    S = latest;
    if (snap(S) !== before) render();
  } catch (error) { console.warn("Could not sync ride updates:", error); }
}
window.addEventListener("storage", event => {
  if (event.key === KEY) syncDriverUpdates();
  if (event.key === "sabay_driver_profile") render();
});
setInterval(syncDriverUpdates, 1000);

function etaText(b) {
  if (!b.km) return "";
  const start = b.status === "Ongoing" && b.since ? b.since
    : b.schedule ? Math.max(Date.now(), new Date(b.schedule).getTime()) : Date.now();
  const time = new Date(start + b.mins * 6e4).toLocaleTimeString("en-PH", { hour: "numeric", minute: "2-digit" });
  return `${b.km.toFixed(1)} km · ${b.mins} min · ETA ${time}`;
}

/* Save the receipt as a PNG image */
function saveReceipt() {
  const box = document.querySelector(".receipt");
  if (!box) return;

  const W = 600, c = document.createElement("canvas"), x = c.getContext("2d");
  const font = (w, n) => `${w} ${n}px Figtree, Arial, sans-serif`;

  const wrap = text => {
    x.font = font(700, 20);
    const out = [""];
    for (const ch of text.split(/(\s+)/).flatMap(w => x.measureText(w).width > 340 ? [...w] : [w])) {
      if (x.measureText(out.at(-1) + ch).width > 340) out.push(ch.trim()); else out[out.length - 1] += ch;
    }
    return out;
  };

  const rows = [...box.querySelectorAll(".line")].map(l => [l.children[0].textContent, wrap(l.children[1].textContent)]);
  const logo = box.querySelector(".rlogo"), lh = 300 * (logo.naturalHeight / logo.naturalWidth);
  c.width = W;
  c.height = lh + 130 + rows.reduce((h, r) => h + 28 + r[1].length * 28, 0);

  x.fillStyle = "#fff"; x.fillRect(0, 0, W, c.height);
  x.drawImage(logo, (W - 300) / 2, 30, 300, lh);
  x.textAlign = "center"; x.fillStyle = "#6B8499"; x.font = font(500, 18);
  const no = box.querySelector(".no").textContent;
  x.fillText(no, W / 2, lh + 65);

  let y = lh + 90;
  for (const [label, value] of rows) {
    x.fillStyle = "#DCEBF7"; x.fillRect(40, y, W - 80, 2);
    x.textAlign = "left"; x.fillStyle = "#6B8499"; x.font = font(500, 20); x.fillText(label, 40, y + 36);
    x.textAlign = "right"; x.fillStyle = "#0C2D48"; x.font = font(700, 20);
    value.forEach((v, i) => x.fillText(v, W - 40, y + 36 + i * 28));
    y += 28 + value.length * 28;
  }

  c.toBlob(blob => {
    if (!blob) return toast("Could not create the image.", true);
    const link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = "Sabay " + no.replace("Receipt ", "") + ".png";
    document.body.appendChild(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 5000);
    toast("Receipt image saved to your downloads.");
  });
}

/* ---------- 4. Rendering ---------- */
function tripRow(b) {
  return `<div class="trip"><div>
    ${where(b)}
    <div class="meta">#${b.id} · ${b.ride || "MotoTaxi"} · ${fmt(b.date)}</div>
    <button type="button" class="mini" data-act="rebook" data-pickup="${esc(b.pickup)}" data-dest="${esc(b.dest)}">${IC.repeat}Book again</button>
  </div><div class="trip-side"><div class="fare">${peso(b.fare)}</div>
    <span class="status ${b.status.toLowerCase()}">${b.status}</span></div></div>`;
}

function render() {
  const cur = activeRide(), riding = !!cur;
  if (cur?.km) $("mapHint").textContent = etaText(cur);
  $("mapCancel").hidden = !riding;
  $("locate").hidden = $("clearMap").hidden = riding;
  window.showRoute?.(cur);

  /* greeting & profile */
  const first = user.full_name.split(" ")[0], h = new Date().getHours();
  $("greet").textContent = h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening";
  document.querySelectorAll(".js-first").forEach(n => n.textContent = first);
  document.querySelectorAll(".js-initial").forEach(n => {
    n.textContent = user.photo ? "" : first[0].toUpperCase();
    n.style.backgroundImage = user.photo ? `url("${user.photo}")` : "";
  });
  document.querySelectorAll(".js-rm").forEach(n => n.hidden = !user.photo);
  Object.entries({ name: user.full_name, username: "@" + user.username, email: user.email, contact: user.contact_number })
    .forEach(([k, v]) => $("p-" + k).textContent = v);
  $("profileView").hidden = editing;
  $("profileForm").hidden = !editing;

  /* current ride */
  const box = $("active");
  if (!cur) {
    box.innerHTML = '<p class="empty">No ride in progress.</p>';
  } else {
    const n = STEP[cur.status];
    box.innerHTML = `<div class="steps">${["Requested", "Rider coming", "On trip"].map((l, i) => `<div class="${n >= i + 1 ? "done" : ""}">${l}</div>`).join("")}</div>
      <div class="leg"><i></i><div><small>Pickup</small>${esc(cur.pickup)}</div></div>
      <div class="leg"><i class="pin"></i><div><small>Destination</small>${esc(cur.dest)}</div></div>
      ${cur.km ? `<div class="leg"><i></i><div><small>Estimated distance, travel time and arrival${cur.road ? "" : " (rough)"}</small>${etaText(cur)}</div></div>` : ""}
      ${cur.schedule ? `<div class="leg"><i></i><div><small>Scheduled</small>${fmt(cur.schedule)}</div></div>` : ""}
      ${["Accepted", "Ongoing"].includes(cur.status) && driverInfo(cur) ? driverCard(cur) : ""}
      <button class="cancel" type="button" data-act="cancel">Cancel ride</button>`;
  }

  /* trips */
  const list = sorted();
  html("recent", list.slice(0, 3), tripRow, "No trips yet.");
  html("allTrips", list.slice(0, 20), tripRow, "No trips yet. Book your first trip from Home.");

  /* saved places */
  html("placeList", S.places, p => `<div class="place"><div>
      <b>${esc(p.label)}</b><span>${esc(p.address)}</span>
      <div class="row-actions">
        <button type="button" class="mini" data-act="use" data-field="pickup" data-value="${esc(p.address)}">Use as pickup</button>
        <button type="button" class="mini" data-act="use" data-field="destination" data-value="${esc(p.address)}">Use as drop-off</button>
      </div></div>
      <button type="button" class="mini danger" style="margin-top:0" data-act="delplace" data-id="${p.id}">Delete</button></div>`,
    "No saved places yet. Add your home or school above.");

  /* messages */
  const drv = currentDriver();
  $("chatWith").innerHTML = drv
    ? `<div class="avatar"${dStyle()}>${dPhoto() ? "" : esc((drv.name.replace(/^Kuya\s+/i, "")[0] || "D").toUpperCase())}</div><div>${esc(drv.name)}<small>Your driver${drv.plate ? " · " + esc(drv.plate) : ""}</small></div>`
    : `<div class="avatar">S</div><div>Sabay support<small>No driver assigned yet</small></div>`;
  const chatBooking = riderChatBooking();
  const convId = conversationId(chatBooking);
  const visibleMessages = S.messages.filter(m => m.conversation_id === convId || (!m.conversation_id && m.from === "admin"));
  html("chat", visibleMessages, m => `<div class="bubble ${m.from === "user" ? "me" : ""}">${esc(m.text)}
      <small>${m.from === "user" ? "You" : m.from === "rider" ? esc(m.name || (drv && drv.name) || "Driver") : "Sabay support"} · ${fmt(m.date)}${m.message_id ? " · " + esc(m.message_id) : ""}</small></div>`,
    "No messages yet for this ride.");
  $("chat").scrollTop = $("chat").scrollHeight;
  renderInbox(drv);

  /* payments */
  html("toPay", unpaid(), b => `<div class="pay-row"><div class="trip" style="padding:0;border:0"><div>
      ${where(b)}<div class="meta">#${b.id}</div></div>
      <div class="fare">${peso(b.fare)}</div></div>
      <div class="pay-form"><label style="flex:1;min-width:0;font-size:12px;font-weight:700;color:var(--muted)">Payment method
        <select aria-label="Payment method" style="display:block;width:100%;margin-top:4px">
          <option value="Cash"${(b.payment_method || b.paymentMethod) === "Cash" ? " selected" : ""}>Cash</option>
          <option value="GCash"${(b.payment_method || b.paymentMethod) === "GCash" ? " selected" : ""}>GCash</option>
          <option value="Maya"${(b.payment_method || b.paymentMethod) === "Maya" ? " selected" : ""}>Maya</option>
        </select>
      </label>
      <button type="button" class="mini solid" data-act="pay" data-id="${b.id}">Pay ${peso(b.fare)}</button></div></div>`,
    "Nothing to pay. Completed rides with a fare show up here.");
  const history = S.payments.slice().sort((x, y) => y.date.localeCompare(x.date));
  html("payHistory", history, p => `<div class="trip"><div><div class="where">Ride #${p.bookingId}</div>
      <div class="meta">${esc(p.method)} · ${fmt(p.date)}</div></div>
      <div class="trip-side"><div class="fare">${peso(p.amount)}</div><span class="status paid">Paid</span></div></div>`,
    "No payments yet.");

  /* receipts */
  const finished = list.filter(b => b.status === "Completed");
  html("receiptList", finished, b => `<div class="trip"><div>
      ${where(b)}<div class="meta">#${b.id} · ${peso(b.fare)}</div></div>
      <button type="button" class="mini solid" style="margin-top:0" data-act="receipt" data-id="${b.id}">${S.receipts[b.id] ? "View" : "Get receipt"}</button></div>`,
    "Receipts are available for completed rides.");

  const rb = viewReceipt && S.bookings.find(b => b.id === viewReceipt), rr = rb && S.receipts[rb.id];
  $("receiptView").innerHTML = rr ? `<div class="receipt"><img class="rlogo" src="${$("logo").src}" alt="Sabay"><div class="no">Receipt ${esc(rr.number)}</div>
      <div class="line"><span>Date</span><span>${new Date(rb.date).toLocaleString("en-PH", { dateStyle: "medium", timeStyle: "short" })}</span></div>
      <div class="line"><span>Passenger</span><span>${esc(user.full_name)}</span></div>
      ${rb.driver ? `<div class="line"><span>Driver</span><span>${esc(rb.driver.name)}</span></div>` : ""}
      <div class="line"><span>Service</span><span>${rb.ride || "MotoTaxi"}</span></div>
      <div class="line"><span>Pickup</span><span>${esc(rb.pickup)}</span></div>
      <div class="line"><span>Destination</span><span>${esc(rb.dest)}</span></div>
      <div class="line"><span>Payment method</span><span>${esc(rr.method || rb.payment_method || rb.paymentMethod || S.payments.find(p => p.bookingId === rb.id)?.method || "Not yet paid")}</span></div>
      <div class="line total"><span>Total</span><span>${peso(rr.total)}</span></div></div>
    <div class="row-actions noprint" style="margin:14px 0">
      <button class="btn" type="button" style="flex:1" data-act="saveimg">Save image</button>
      <button class="btn" type="button" style="flex:1;background:var(--pale);color:var(--blue-dark)" data-act="closereceipt">Close</button></div>` : "";
}

function renderInbox(drv) {
  const activeBooking = riderChatBooking();
  const chatEnabled = !!activeBooking && ["Accepted", "Ongoing"].includes(activeBooking.status) && !!driverInfo(activeBooking);
  const chatsTab = document.querySelector('[data-act="msgtab"][data-v="chats"]');
  if (chatsTab) chatsTab.hidden = false;
  if (!chatEnabled) chatOpen = false;
  document.querySelectorAll('[data-act="msgtab"]').forEach(n => {
    n.classList.toggle("on", n.dataset.v === msgTab);
    n.setAttribute("aria-pressed", n.dataset.v === msgTab);
  });
  $("notifList").hidden = msgTab !== "notifs";
  $("chatList").hidden = msgTab !== "chats" || chatOpen;
  $("chatBox").hidden = !chatEnabled || msgTab !== "chats" || !chatOpen;
  const activeConvId = conversationId(activeBooking);
  const chatMessages = chatEnabled ? S.messages.filter(m => m.conversation_id === activeConvId) : [];
  const last = chatMessages.at(-1);
  const chatRows = chatEnabled && !deletedConversation(activeConvId) ? [last || { text: `Ride #${activeBooking.id} · Start conversation`, date: activeBooking.date, from: "driver" }] : [];
  html("chatList", chatRows, m => `<div class="inbox-row">
      <button type="button" class="item" data-act="openchat">
        <i${drv ? dStyle() : ""}>${drv && dPhoto() ? "" : esc((drv ? drv.name.replace(/^Kuya\s+/i, "")[0] || "D" : "S").toUpperCase())}</i>
        <span class="txt"><span class="top"><b>${esc(drv ? drv.name : "Sabay support")}</b><time>${day(m.date)}</time></span>
        <span class="sub">${m.from === "user" ? "You: " : ""}${esc(m.text)}</span></span>
      </button>
      <button type="button" class="item-delete" data-delete-conversation="${esc(activeConvId)}" aria-label="Delete chat" title="Delete chat">Delete</button>
    </div>`,
    chatEnabled ? "No chats yet." : "Driver messaging will be available once your booking is accepted.");

  const notifications = visibleNotifications();
  html("notifList", notifications, n => `<div class="inbox-row">
      <button type="button" class="item ${openNotif === n.id ? "open" : ""}" data-act="notif" data-id="${esc(n.id)}">
        <i>${ICONS[n.icon] || ICONS.card}</i>
        <span class="txt"><span class="top"><b>${esc(n.title)}</b><time>${day(n.date)}</time></span>
        <span class="bottom"><span class="sub">${esc(n.text)}</span>${n.read ? "" : '<span class="dot" aria-label="Unread"></span>'}</span></span>
      </button>
      <button type="button" class="item-delete" data-delete-notification="${esc(n.id)}" aria-label="Delete notification: ${esc(n.title)}" title="Delete notification">Delete</button>
    </div>`,
    "No notifications.");
}

/* ---------- 5. Forms ---------- */
$("bookForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const pickup = $("pickup").value.trim(), dest = $("destination").value.trim(), sch = $("schedule").value;
  const paymentMethod = $("bookingPaymentMethod").value;

  if (!pickup || !dest) return toast("Enter both a pickup and a destination.", true);
  if (!paymentMethod) return toast("Choose your payment method before booking.", true);
  if (pickup.toLowerCase() === dest.toLowerCase()) return toast("Pickup and destination must be different.", true);
  if (sch && (isNaN(new Date(sch)) || new Date(sch) <= new Date())) return toast("Pick a schedule in the future.", true);
  if (activeRide()) return toast("You already have a ride in progress.", true);

  /* Create a Pending booking for the driver dashboard (includes passenger info) */
  add(S.bookings, {
    ride,
    ...window.mapPoints?.(),
    pickup,
    dest,
    schedule: sch || null,
    fare: 0,
    payment_method: paymentMethod,
    paymentMethod: paymentMethod,
    payment_status: "Unpaid",
    status: "Pending",
    passenger: user.full_name,
    rider_id: String(window.SABAY_USER?.id || ""),
    phone: user.contact_number,
    driver_id: null,
    driver_name: null
  });

  $("bookForm").reset();
  done("Ride requested. Finding you a rider…");
  window.scrollTo(0, 0);
});

$("placeForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const label = $("placeLabel").value.trim(), address = $("placeAddr").value.trim();
  if (!label || !address) return toast("Give the place a name and an address.", true);
  if (S.places.length >= 10) return toast("You can save up to 10 places. Remove one first.", true);
  S.places.unshift({ id: nextId(S.places), label, address });
  $("placeForm").reset();
  done("Place saved.");
});

$("profileForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const name = $("f-name").value.trim().replace(/\s+/g, " ");
  const username = $("f-username").value.trim().replace(/^@/, "");
  const email = $("f-email").value.trim();
  const contact = $("f-contact").value.trim();
  const digits = contact.replace(/[\s\-()]/g, "");

  if (name.length < 2) return toast("Enter your full name.", true);
  if (!/^[A-Za-z0-9_.]{3,20}$/.test(username)) return toast("Username: 3–20 letters, numbers, . or _", true);
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return toast("Enter a valid email address.", true);
  if (!/^(\+?63|0)9\d{9}$/.test(digits)) return toast("Enter a valid mobile number, e.g. 0917 123 4567.", true);

  Object.assign(user, { full_name: name, username, email, contact_number: contact });
  saveProfile();
  try { sessionStorage.setItem("sabay_demo_user", name); } catch (e) {}

  /* keep an active ride's passenger info up to date for the driver */
  const a = activeRide();
  if (a) { a.passenger = name; a.phone = contact; }

  editing = false;
  done("Profile updated.");
});

/* Messages are manual only: no automatic replies are generated */
$("chatForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const text = $("chatText").value.trim();
  if (!text) return toast("Type a message first.", true);
  const booking = riderChatBooking();
  if (!booking || !["Accepted", "Ongoing"].includes(booking.status) || !driverInfo(booking)) return toast("You can message your driver after the ride is accepted.", true);
  const convId = conversationId(booking);
  add(S.messages, {
    message_id: messageId(), conversation_id: convId, booking_id: booking.id,
    rider_id: RIDER_ID || String(booking.rider_id || ""),
    driver_id: String(driverInfo(booking).id || booking.driver_id || ""),
    from: "user", name: user.full_name, text
  });
  $("chatForm").reset();
  done();
});

/* Profile photo: pick from gallery, crop to a square and shrink it */
$("photoIn").addEventListener("change", e => {
  const f = e.target.files[0];
  e.target.value = "";
  if (!f) return;
  if (!f.type.startsWith("image/")) return toast("Please choose an image file.", true);

  const url = URL.createObjectURL(f), img = new Image();
  img.onload = () => {
    const s = Math.min(img.width, img.height), c = document.createElement("canvas");
    c.width = c.height = 256;
    c.getContext("2d").drawImage(img, (img.width - s) / 2, (img.height - s) / 2, s, s, 0, 0, 256, 256);
    URL.revokeObjectURL(url);
    user.photo = c.toDataURL("image/jpeg", .82);
    saveProfile();
    render();
    toast("Profile photo updated.");
  };
  img.onerror = () => { URL.revokeObjectURL(url); toast("Could not read that image.", true); };
  img.src = url;
});

/* ---------- 6. Button actions ---------- */
function fillForm(pickup, dest) {
  if (pickup !== null) $("pickup").value = pickup;
  if (dest !== null) $("destination").value = dest;
  location.hash = "#home";
  setTimeout(() => $(dest !== null && pickup === null ? "pickup" : "destination").focus(), 60);
}

$("chatList").addEventListener("click", e => {
  const button = e.target.closest("[data-delete-conversation]");
  if (!button) return;
  e.preventDefault(); e.stopPropagation();
  const id = String(button.dataset.deleteConversation || "");
  if (!id || !confirm("Delete this chat? Its messages will be removed from both rider and driver dashboards.")) return;
  S.deleted_conversation_ids = [...new Set([...(S.deleted_conversation_ids || []).map(String), id])];
  const related = S.messages.filter(m => String(m.conversation_id || "") === id);
  S.deleted_message_ids = [...new Set([...(S.deleted_message_ids || []).map(String), ...related.map(messageKey)])];
  S.messages = S.messages.filter(m => String(m.conversation_id || "") !== id);
  chatOpen = false;
  done("Chat deleted.");
});

$("notifList").addEventListener("click", e => {
  const button = e.target.closest("[data-delete-notification]");
  if (!button) return;
  e.preventDefault(); e.stopPropagation();
  const id = String(button.dataset.deleteNotification || "");
  if (!id || !confirm("Delete this notification?")) return;
  S.deleted_notification_ids = [...new Set([...(S.deleted_notification_ids || []).map(String), id])];
  done("Notification deleted.");
});

document.addEventListener("click", ev => {
  const btn = ev.target.closest("[data-act]");
  if (!btn) return;
  const d = btn.dataset, a = activeRide();

  switch (d.act) {
    case "editprofile":
      $("f-name").value = user.full_name;
      $("f-username").value = user.username;
      $("f-email").value = user.email;
      $("f-contact").value = user.contact_number;
      editing = true;
      render();
      $("f-name").focus();
      break;

    case "cancelprofile":
      editing = false;
      render();
      break;

    case "pickphoto":
      $("photoIn").click();
      break;

    case "rmphoto":
      delete user.photo;
      saveProfile();
      render();
      toast("Profile photo removed.");
      break;

    case "gochat":
      msgTab = "chats"; chatOpen = true; render();
      break;

    case "msgtab":
      msgTab = d.v; chatOpen = false; render();
      break;

    case "openchat":
      chatOpen = true; render();
      break;

    case "closechat":
      chatOpen = false; render();
      break;

    case "notif": {
      const n = S.notifs.find(x => x.id === +d.id);
      if (!n) break;
      n.read = true;
      openNotif = openNotif === n.id ? null : n.id;
      done();
      break;
    }

    case "trash":
      if (msgTab === "notifs") {
        const ids = visibleNotifications().map(n => String(n.id));
        if (ids.length && confirm("Delete all notifications?")) {
          S.deleted_notification_ids = [...new Set([...(S.deleted_notification_ids || []).map(String), ...ids])];
          done("Notifications deleted.");
        }
      } else {
        const booking = riderChatBooking();
        const convId = conversationId(booking);
        const ownMessages = S.messages.filter(m => m.conversation_id === convId || (!m.conversation_id && m.from === "admin"));
        if ((booking || ownMessages.length) && confirm("Delete this chat? Its messages will be removed from both rider and driver dashboards.")) {
          S.deleted_conversation_ids = [...new Set([...(S.deleted_conversation_ids || []).map(String), ...(convId ? [convId] : [])])];
          S.deleted_message_ids = [...new Set([...(S.deleted_message_ids || []).map(String), ...ownMessages.map(messageKey)])];
          const gone = new Set(S.deleted_message_ids);
          S.messages = S.messages.filter(m => !gone.has(messageKey(m)) && m.conversation_id !== convId);
          chatOpen = false;
          done("Chat deleted.");
        }
      }
      break;

    case "rebook":
      fillForm(d.pickup, d.dest);
      break;

    case "use":
      fillForm(d.field === "pickup" ? d.value : null, d.field === "destination" ? d.value : null);
      break;

    case "cancel":
      if (a && confirm("Cancel this ride?")) {
        a.status = "Cancelled";
        a.cancelled_at = new Date().toISOString();
        a.cancelled_by = "rider";
        done("Ride cancelled.");
      }
      break;

    case "delplace":
      if (confirm("Remove this place?")) {
        S.places = S.places.filter(p => p.id !== +d.id);
        done("Place removed.");
      }
      break;

    case "pay": {
      const b = S.bookings.find(x => x.id === +d.id);
      const method = btn.parentElement.querySelector("select").value;
      if (!b || paidIds().includes(b.id)) return toast("That ride is already paid.", true);
      /* Keep the chosen method on the booking itself so the driver dashboard
         can read it from the shared booking record as well as payment history. */
      b.payment_method = method;
      b.paymentMethod = method; // compatibility with older dashboard builds
      b.payment_status = "Paid";
      b.paid_at = new Date().toISOString();
      add(S.payments, { bookingId: b.id, amount: b.fare, method, date: new Date().toISOString() });
      if (S.receipts[b.id]) S.receipts[b.id].method = method;
      done("Payment recorded. Thank you!");
      break;
    }

    case "receipt": {
      const b = S.bookings.find(x => x.id === +d.id);
      if (!b) break;
      if (!S.receipts[b.id]) {
        const payment = S.payments.find(p => p.bookingId === b.id);
        S.receipts[b.id] = { number: "SBY-" + String(b.id).padStart(6, "0"), total: b.fare, method: payment?.method || "Not yet paid" };
      }
      viewReceipt = b.id;
      save();
      render();
      window.scrollTo(0, 0);
      break;
    }

    case "closereceipt":
      viewReceipt = null;
      render();
      break;

    case "saveimg":
      saveReceipt();
      break;

    case "reset":
      if (confirm("Reset all demo data?")) {
        S = seed();
        viewReceipt = null;
        save();
        render();
        location.hash = "#home";
        toast("Demo data reset.");
      }
      break;

    case "logout":
      if (confirm("Log out?")) {
        try {
          sessionStorage.removeItem("sabay_demo_user");
          sessionStorage.removeItem("sabay_demo_role");
        } catch (e) {}
        toast("You have been logged out.");
        setTimeout(() => location.replace(LOGIN_PAGE + "#login"), 600);
      }
      break;
  }
});

/* ---------- 7. Navigation ---------- */
const views = ["home", "trips", "places", "messages", "payments", "receipts", "profile"];

function show() {
  let t = location.hash.replace("#", "");
  if (!views.includes(t)) t = "home";

  if (t !== "profile" && editing) { editing = false; render(); }

  views.forEach(n => $("v-" + n).classList.toggle("on", n === t));
  document.querySelectorAll("[data-tab]").forEach(a => a.classList.toggle("on", a.dataset.tab === t));

  if (t === "messages") $("chat").scrollTop = $("chat").scrollHeight;
  else window.scrollTo(0, 0);
}

window.addEventListener("hashchange", show);
document.querySelectorAll(".js-logo").forEach(n => n.src = $("logo").src);
$("favicon").href = $("logo").src;

render();
show();
loadFromDatabase();
setInterval(loadFromDatabase, 3000);

/* ---------- 8. Map (Leaflet + OpenStreetMap) ---------- */
(function () {
  const box = $("map");

  if (!window.L) {
    box.textContent = "Map needs an internet connection.";
    return;
  }

  /* Occidental Mindoro only (rectangle that includes Lubang Island) */
  const AREA = [[12.15, 119.95], [13.90, 121.35]];
  const inArea = p =>
    p.lat >= AREA[0][0] && p.lat <= AREA[1][0] &&
    p.lng >= AREA[0][1] && p.lng <= AREA[1][1];
  const outside = () => toast("Sabay is available in Occidental Mindoro only.", true);

  const map = L.map(box, { maxBounds: AREA, maxBoundsViscosity: 1, minZoom: 9 })
    .setView([13.2233, 120.596], 14);

  L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 19,
    bounds: AREA,
    attribution: "&copy; OpenStreetMap contributors"
  }).addTo(map);

  const pins = {};
  const color = { pickup: "#1597E5", destination: "#B42318" };
  let line = null;

  function draw() {
    if (line) { line.remove(); line = null; }

    if (pins.pickup && pins.destination) {
      const pts = [pins.pickup.getLatLng(), pins.destination.getLatLng()];
      line = L.polyline(pts, { color: "#0A6FB8", weight: 4, dashArray: "8 8" }).addTo(map);
      map.fitBounds(pts, { padding: [30, 30], maxZoom: 16 });
    }

    if (!activeRide()) {
      $("mapHint").textContent = !pins.pickup
        ? "Tap the map to set pickup."
        : !pins.destination
          ? "Now tap your destination."
          : "Straight-line preview.";
    }
  }

  function remove(key) {
    if (pins[key]) { pins[key].remove(); delete pins[key]; }
  }

  function setPin(key, pos, label) {
    remove(key);
    pins[key] = L.circleMarker(pos, { radius: 9, color: "#fff", weight: 3, fillColor: color[key], fillOpacity: 1 }).addTo(map);
    $(key).value = label || "Pinned " + pos.lat.toFixed(5) + ", " + pos.lng.toFixed(5);
    draw();
  }

  function clear() {
    remove("pickup");
    remove("destination");
    draw();
  }

  /* map interactions */
  map.on("click", e =>
    activeRide() ||
    (inArea(e.latlng) ? setPin(pins.pickup ? "destination" : "pickup", e.latlng) : outside())
  );

  ["pickup", "destination"].forEach(k =>
    $(k).addEventListener("input", () => { remove(k); draw(); })
  );

  $("clearMap").addEventListener("click", () => {
    clear();
    $("pickup").value = "";
    $("destination").value = "";
  });

  $("bookForm").addEventListener("reset", clear);

  document.addEventListener("click", e => {
    if (e.target.closest('[data-act="rebook"],[data-act="use"],[data-act="reset"]')) clear();
  });

  /* geolocation */
  $("locate").addEventListener("click", () => map.locate());

  map.on("locationfound", e =>
    activeRide() ||
    (inArea(e.latlng)
      ? setPin("pickup", e.latlng, "My location (" + e.latlng.lat.toFixed(5) + ", " + e.latlng.lng.toFixed(5) + ")")
      : outside())
  );

  map.on("locationfound", e =>
    !activeRide() && inArea(e.latlng) && map.setView(e.latlng, 16)
  );

  map.on("locationerror", () =>
    toast("Could not get your location. Tap the map instead.", true)
  );

  /* route of the ride in progress */
  const trip = L.layerGroup().addTo(map);
  let shown = null, bounds = null;

  const fit = () =>
    bounds && map.fitBounds(bounds, {
      paddingTopLeft: [40, 40],
      paddingBottomRight: [40, 90],
      maxZoom: 16
    });

  const point = p => ({ lat: p.lat, lng: p.lng });

  async function find(text) {
    const pinned = text.match(/(-?\d+\.\d+), (-?\d+\.\d+)/);
    if (pinned) return { lat: +pinned[1], lng: +pinned[2] };

    const r = await fetch(
      "https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&bounded=1&viewbox=119.95,13.90,121.35,12.15&q=" +
      encodeURIComponent(text)
    );
    const x = (await r.json())[0];
    return x ? { lat: +x.lat, lng: +x.lon } : null;
  }

  function mark(p, key, label) {
    L.circleMarker(p, { radius: 9, color: "#fff", weight: 3, fillColor: color[key], fillOpacity: 1 })
      .bindTooltip(label, { permanent: true, direction: "top" })
      .addTo(trip);
  }

  window.mapPoints = () => ({
    from: pins.pickup && point(pins.pickup.getLatLng()),
    to: pins.destination && point(pins.destination.getLatLng())
  });

  window.showRoute = async b => {
    const id = b ? b.id + b.date : null;
    if (id === shown) return;

    shown = id;
    bounds = null;
    trip.clearLayers();

    if (!b) return draw();

    remove("pickup");
    remove("destination");
    draw();
    $("mapHint").textContent = "Loading your route…";

    try {
      const from = b.from || await find(b.pickup);
      const to = b.to || await find(b.dest);

      if (id !== shown) return;

      if (!from || !to) {
        $("mapHint").textContent = "Place not found. Tap the map to pin when booking.";
        return;
      }

      b.from = from;
      b.to = to;
      save();

      mark(from, "pickup", "Current location");
      mark(to, "destination", "Destination");

      const route = L.polyline([from, to], { color: "#0A6FB8", weight: 5, dashArray: "8 8" }).addTo(trip);
      bounds = [from, to];
      fit();

      /* Rough estimate first: straight-line distance at an assumed 30 km/h */
      const rad = Math.PI / 180;
      const h =
        Math.sin((to.lat - from.lat) * rad / 2) ** 2 +
        Math.cos(from.lat * rad) * Math.cos(to.lat * rad) *
        Math.sin((to.lng - from.lng) * rad / 2) ** 2;

      const estimate = (km, mins, road) => {
        Object.assign(b, { km, mins: Math.max(1, Math.ceil(mins)), road });
        save();
        render();
      };

      const direct = 12742 * Math.asin(Math.sqrt(h));
      estimate(direct, direct * 2, false);

      /* Then replace it with the real road route */
      const r = await fetch(
        `https://router.project-osrm.org/route/v1/driving/${from.lng},${from.lat};${to.lng},${to.lat}?overview=full&geometries=geojson`
      );
      const road = (await r.json()).routes?.[0];

      if (!road || id !== shown) return;

      route.setLatLngs(road.geometry.coordinates.map(c => [c[1], c[0]])).setStyle({ dashArray: null });
      bounds = route.getBounds();
      fit();

      estimate(road.distance / 1000, road.duration / 60, true);
    } catch (e) {
      if (id === shown && !bounds) {
        $("mapHint").textContent = "Could not load the route. Check your internet.";
        shown = null;
      }
    }
  };

  window.addEventListener("hashchange", () =>
    setTimeout(() => { map.invalidateSize(); fit(); }, 50)
  );

  render();
})();
</script>
</body>
</html>