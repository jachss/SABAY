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
            // Keep chat and notification deletions durable when either dashboard saves an older snapshot.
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

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'driver') {
    header('Location: index.php'); exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#1597E5">
<title>Sabay Driver</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.js"></script>
<style>
:root{--navy:#1597E5;--navy2:#5BC4FF;--orange:#1597E5;--orange2:#5BC4FF;--deep:#0A6FB8;--blue:#1597E5;--sky:#5BC4FF;--bg:#F5FAFF;--card:#fff;--ink:#0C2D48;--muted:#6B8499;--line:#DCEBF7;--ok:#12A86B;--warn:#9A6200;--bad:#D92D20}
*{margin:0;padding:0;box-sizing:border-box;font-family:"Plus Jakarta Sans",system-ui,Arial,sans-serif;-webkit-tap-highlight-color:transparent}
html,body{height:100%}
body{background:#CFE8FA;color:var(--ink);line-height:1.45}
a{color:inherit;text-decoration:none}
button{font:inherit}
:focus-visible{outline:3px solid var(--sky);outline-offset:2px}
.app{max-width:480px;min-height:100%;margin:0 auto;background:var(--bg);position:relative;box-shadow:0 0 60px -20px rgba(10,111,184,.5)}
.view{display:none}
.view.on{display:block}
#v-home{position:relative;height:100vh;height:100dvh;overflow:hidden;background:#DDEFFC}
#map{position:absolute;inset:0;z-index:0;display:grid;place-items:center;color:var(--muted);font-size:13px}
.leaflet-container{font-family:inherit}
.topbar{position:absolute;z-index:5;top:calc(12px + env(safe-area-inset-top,0px));left:12px;right:12px;display:flex;align-items:center;gap:8px}
.chipbox{background:var(--navy);color:#fff;border-radius:18px;padding:6px 14px 6px 6px;display:flex;align-items:center;gap:10px;box-shadow:0 10px 24px -10px rgba(10,111,184,.7);min-width:0}
.av{width:38px;height:38px;border-radius:14px;background:linear-gradient(145deg,var(--orange),var(--orange2));display:grid;place-items:center;font-weight:800;color:#fff;flex:none}
.chipbox small{display:block;font-size:11px;color:#DDF2FF;line-height:1.1}
.chipbox b{font-size:15px;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;display:block}
.earn{margin-left:auto;background:#fff;border-radius:18px;padding:7px 14px;box-shadow:0 10px 24px -12px rgba(10,111,184,.5);text-align:right}
.earn small{display:block;font-size:11px;color:var(--muted);font-weight:700;line-height:1.1}
.earn b{font-size:17px;font-weight:800;color:var(--orange)}
.round{width:44px;height:44px;border-radius:16px;background:#fff;border:0;display:grid;place-items:center;font-size:18px;font-weight:800;color:var(--deep);box-shadow:0 10px 24px -12px rgba(10,111,184,.5);cursor:pointer;flex:none}
.mapbtn{position:absolute;z-index:5;right:12px;top:calc(68px + env(safe-area-inset-top,0px))}
.pin{width:34px;height:34px;border-radius:50% 50% 50% 0;transform:rotate(-45deg);display:grid;place-items:center;border:3px solid #fff;box-shadow:0 6px 14px rgba(10,111,184,.4)}
.pin span{transform:rotate(45deg);color:#fff;font-weight:800;font-size:12px}
.pin.p{background:var(--sky)}.pin.d{background:var(--deep)}
.fare-chip{background:var(--deep);color:#fff;font-weight:800;font-size:12px;padding:4px 9px;border-radius:12px;border:2px solid #fff;white-space:nowrap;box-shadow:0 6px 14px rgba(10,111,184,.4);width:max-content}
.me-dot{width:16px;height:16px;border-radius:50%;background:var(--blue);border:3px solid #fff;box-shadow:0 0 0 8px rgba(21,151,229,.25)}
.sheet{position:absolute;z-index:6;left:10px;right:10px;bottom:calc(88px + env(safe-area-inset-bottom,0px));max-height:62%;display:flex;flex-direction:column;background:var(--card);border-radius:28px;box-shadow:0 -6px 40px -10px rgba(10,111,184,.45)}
.grab{border:0;background:none;padding:10px 0 4px;cursor:pointer;display:block;width:100%}
.grab::after{content:"";display:block;width:44px;height:5px;border-radius:9px;background:var(--line);margin:0 auto}
.status{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:6px 18px 14px}
.status b{font-size:19px;font-weight:800;display:block}
.status small{color:var(--muted);font-size:13px}
.status.on b{color:var(--ok)}
.go{flex:none;width:72px;height:72px;border-radius:50%;border:0;cursor:pointer;color:#fff;font-weight:800;font-size:17px;letter-spacing:.02em;background:linear-gradient(145deg,var(--orange),var(--orange2));box-shadow:0 12px 24px -8px rgba(21,151,229,.8);position:relative;transition:transform .1s}
.go:active{transform:scale(.94)}
.go::before{content:"";position:absolute;inset:-7px;border-radius:50%;border:3px solid rgba(21,151,229,.35);animation:pulse 1.8s infinite}
.status.on .go{background:linear-gradient(145deg,#0E8F5A,var(--ok));box-shadow:0 12px 24px -8px rgba(18,168,107,.8)}
.status.on .go::before{border-color:rgba(18,168,107,.35)}
@keyframes pulse{0%{transform:scale(.92);opacity:1}100%{transform:scale(1.25);opacity:0}}
.sbody{overflow-y:auto;padding:0 14px 16px;border-top:1px solid var(--line);scrollbar-width:none}
.sbody::-webkit-scrollbar{display:none}
.sheet.min .sbody{display:none}
.sheet.min .status{padding-bottom:18px}
.kpis{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:14px 0 4px}
.kpi{background:var(--bg);border-radius:16px;padding:10px 12px}
.kpi small{display:block;color:var(--muted);font-size:11.5px;font-weight:700}
.kpi b{font-size:17px;font-weight:800}
.shead{display:flex;justify-content:space-between;align-items:baseline;margin:16px 4px 8px}
.shead h3{font-size:16px;font-weight:800}
.shead span{color:var(--muted);font-size:12.5px;font-weight:700}
.empty{text-align:center;color:var(--muted);padding:16px 6px;font-size:14.5px;background:var(--bg);border-radius:18px}
.tl{position:relative;padding-left:26px;margin:12px 0}
.tl::before{content:"";position:absolute;left:7px;top:10px;bottom:14px;border-left:2px dashed #BBDDF5}
.tl div{position:relative;font-weight:700;font-size:14.5px;padding:3px 0 9px}
.tl div:last-child{padding-bottom:0}
.tl div::before{content:"";position:absolute;left:-26px;top:6px;width:16px;height:16px;border-radius:50%;background:#fff;border:4px solid var(--blue)}
.tl div.d::before{border-color:var(--orange);border-radius:50% 50% 50% 0;transform:rotate(-45deg);background:var(--orange);border-width:3px}
.tl small{display:block;color:var(--muted);font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.rq{background:var(--bg);border-radius:22px;padding:14px;margin-bottom:10px}
.rq-top{display:flex;justify-content:space-between;align-items:center;gap:10px}
.est{background:var(--deep);color:#fff;font-weight:800;font-size:18px;padding:5px 14px;border-radius:14px}
.rq-top small{color:var(--muted);font-weight:700;font-size:12.5px;text-align:right}
.tag{display:inline-block;padding:3px 10px;border-radius:999px;font-size:11.5px;font-weight:700;background:#FFF1D6;color:var(--warn)}
.tag.ok{background:#DCFCE7;color:#15803D}
.row{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.btn{padding:14px 16px;border:0;border-radius:16px;background:linear-gradient(145deg,var(--orange),var(--orange2));color:#fff;font-weight:800;font-size:15px;cursor:pointer;transition:transform .1s;display:inline-block;text-align:center}
.btn:active{transform:scale(.97)}
.btn.grow{flex:1}
.btn.navy{background:var(--navy)}
.btn.ghost{background:#fff;color:var(--deep);border:1.5px solid var(--line)}
.btn.ok{background:linear-gradient(145deg,#0E8F5A,var(--ok))}
.btn.line{background:#fff;color:var(--bad);border:1.5px solid var(--line)}
.trip-card{background:linear-gradient(160deg,var(--deep),var(--navy));color:#fff;border-radius:24px;padding:16px;margin-top:14px}
.trip-card .tl small{color:#DDF2FF}
.trip-card .tl::before{border-color:rgba(255,255,255,.55)}
.trip-card .tl div::before{background:var(--navy);border-color:#fff}
.trip-card .tl div.d::before{background:#fff}
.trip-top{display:flex;justify-content:space-between;align-items:center}
.stage{background:rgba(255,255,255,.14);padding:5px 12px;border-radius:99px;font-size:12.5px;font-weight:800}
.fare-big{font-size:24px;font-weight:800;color:#fff}
.pax{display:flex;align-items:center;gap:10px;margin-top:12px}
.pax .av{width:42px;height:42px}
.pax div.n{flex:1;min-width:0}
.pax b{display:block;font-size:15px}
.pax small{color:#DDF2FF;font-size:12px}
.rb{width:42px;height:42px;border-radius:14px;background:rgba(255,255,255,.14);display:grid;place-items:center;font-size:18px}
.infos{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;font-size:12.5px;font-weight:700;color:#fff}
.infos span{background:rgba(255,255,255,.1);padding:4px 10px;border-radius:99px}
.fare-in{display:flex;align-items:center;gap:10px;margin-top:12px;font-weight:800;font-size:18px}
.fare-in input{flex:1;padding:12px 14px;border-radius:16px;border:0;font-size:18px;font-weight:800;background:#fff;color:var(--deep);width:100%}
.trip-card .btn.ghost{background:rgba(255,255,255,.12);color:#fff;border:0}
.trip-card .btn.line{background:transparent;color:#fff;border:1.5px solid rgba(255,255,255,.6)}
.phead{background:linear-gradient(160deg,var(--deep),var(--navy) 60%,var(--sky));color:#fff;padding:calc(24px + env(safe-area-inset-top,0px)) 20px 70px;border-radius:0 0 32px 32px}
.phead h1{font-size:26px;font-weight:800}
.phead small{color:#DDF2FF;font-size:14px}
.pbody{padding:0 16px calc(110px + env(safe-area-inset-bottom,0px));margin-top:-48px;position:relative}
.panel{background:#fff;border-radius:24px;padding:18px;margin-bottom:14px;box-shadow:0 12px 30px -20px rgba(10,111,184,.5)}
.big{background:linear-gradient(145deg,var(--orange),var(--orange2));color:#fff;border-radius:26px;padding:20px;margin-bottom:14px;box-shadow:0 18px 36px -16px rgba(21,151,229,.7)}
.big small{display:block;font-weight:700;opacity:.9}
.big strong{font-size:34px;font-weight:800;letter-spacing:-.02em}
.big .two{display:flex;gap:10px;margin-top:12px}
.big .two div{flex:1;background:rgba(255,255,255,.2);border-radius:16px;padding:8px 12px}
.big .two b{display:block;font-size:17px}
.bars{display:flex;align-items:flex-end;gap:8px;height:120px;margin-top:6px}
.bar{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:6px}
.bar i{display:block;width:100%;border-radius:10px 10px 6px 6px;background:#D6EBFA;min-height:6px}
.bar.today i{background:linear-gradient(180deg,var(--orange2),var(--orange))}
.bar small{font-size:11px;color:var(--muted);font-weight:700}
.panel h3{font-size:16px;font-weight:800;margin-bottom:10px}
.trip{display:flex;justify-content:space-between;gap:12px;padding:14px 0;border-top:1px solid var(--line)}
.trip:first-of-type{border-top:0;padding-top:0}
.where{font-weight:700;font-size:14.5px}
.where span{color:var(--muted);font-weight:500}
.meta{color:var(--muted);font-size:12.5px;margin-top:2px}
.trip-side{text-align:right;flex:none}
.fare{font-weight:800}

/* ---- Messages (list style) ---- */
#v-messages,#v-chat{background:#fff;min-height:100vh;min-height:100dvh}
.mhead{display:flex;justify-content:space-between;align-items:center;padding:calc(30px + env(safe-area-inset-top,0px)) 20px 6px}
.mhead h1{font-size:30px;font-weight:800;letter-spacing:-.01em}
.trash{width:44px;height:44px;border:0;background:none;color:var(--ink);display:grid;place-items:center;cursor:pointer;border-radius:14px}
.trash[hidden]{display:none}
.trash svg{width:28px;height:28px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.seg{display:flex;gap:14px;padding:14px 20px 10px}
.seg button{flex:1;height:50px;border:0;border-radius:999px;background:#E8F4FD;color:var(--deep);font-weight:700;font-size:16px;cursor:pointer;position:relative}
.seg button.on{background:var(--ink);color:#fff}
.seg .sd{position:absolute;top:10px;right:20px;width:10px;height:10px;border-radius:50%;background:var(--bad)}
.seg .sd[hidden]{display:none}
#mlist{padding:10px 14px calc(120px + env(safe-area-inset-bottom,0px))}
.mrow{display:flex;gap:12px;align-items:center;padding:14px 6px;cursor:pointer;border-radius:18px;min-width:0}.mrow .mtx{min-width:0;flex:1}
.item-delete{display:inline-flex!important;align-items:center;justify-content:center;min-width:66px;min-height:38px;border:1px solid #fecaca;border-radius:10px;background:#fff0f0;color:#b91c1c;padding:8px 10px;font-size:12px;font-weight:800;cursor:pointer;flex:none;position:relative;z-index:2;pointer-events:auto}
.item-delete:active{background:#ffdede;transform:scale(.97)}
.mrow:active{background:var(--bg)}
.mic{width:56px;height:56px;border-radius:50%;background:#E6F4FD;color:var(--deep);display:grid;place-items:center;flex:none;font-weight:800;font-size:20px}
.mic svg{width:26px;height:26px;fill:currentColor}
.mtx{flex:1;min-width:0}
.mt,.mp{display:flex;align-items:center;justify-content:space-between;gap:10px}
.mt b{font-size:16.5px;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mrow.un .mt b{font-weight:700}
.mt span{font-size:13.5px;font-weight:600;flex:none}
.mp p{color:var(--muted);font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:2px}
.rd{width:14px;height:14px;border-radius:50%;background:var(--bad);flex:none}
.mempty{text-align:center;color:var(--muted);padding:60px 20px;font-size:15px}

/* ---- Chat thread ---- */
.chead{display:flex;align-items:center;gap:12px;padding:calc(18px + env(safe-area-inset-top,0px)) 14px 14px;border-bottom:1px solid var(--line);position:sticky;top:0;background:#fff;z-index:3}
.back{width:42px;height:42px;border-radius:14px;display:grid;place-items:center;font-size:30px;line-height:1;color:var(--ink);background:var(--bg)}
.chead .av{width:44px;height:44px;border-radius:50%}
.chead b{display:block;font-size:17px}
.chead small{color:var(--muted);font-size:12.5px;font-weight:600}
.chat{display:flex;flex-direction:column;gap:8px;overflow-y:auto;padding:16px 14px;min-height:calc(100dvh - 240px)}
.chat-delete{display:block;margin:5px 0 0 auto;padding:3px 8px;border:0;border-radius:6px;background:transparent;color:#dc2626;font-size:11px;font-weight:700;cursor:pointer}
.chat-delete:active{background:#fee2e2}

.bubble{max-width:82%;padding:10px 14px;border-radius:18px 18px 18px 6px;font-size:15px;word-break:break-word;background:#EAF3FA;align-self:flex-start}
.bubble.me{align-self:flex-end;background:var(--navy);color:#fff;border-radius:18px 18px 6px 18px}
.bubble small{display:block;font-size:11px;opacity:.7;margin-top:3px}
.compose{display:flex;gap:8px;position:sticky;bottom:calc(92px + env(safe-area-inset-bottom,0px));padding:10px 14px;background:#fff;border-top:1px solid var(--line)}
.compose textarea{flex:1;resize:none;height:50px;padding:13px 14px;border-radius:16px;border:1.5px solid var(--line);font-size:16px;background:var(--bg);color:var(--ink)}
.compose .btn{padding:0 20px}
.cpad{height:100px}

.tabs{position:fixed;z-index:20;left:50%;transform:translateX(-50%);bottom:calc(12px + env(safe-area-inset-bottom,0px));width:calc(100% - 28px);max-width:452px;background:var(--navy);border-radius:26px;display:flex;padding:7px;box-shadow:0 16px 36px -12px rgba(10,111,184,.8)}
.tabs a{flex:1;text-align:center;font-size:11.5px;font-weight:700;color:#DDF2FF;padding:8px 0 6px;border-radius:20px;position:relative}
.tabs svg{display:block;width:24px;height:24px;margin:0 auto 2px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linejoin:round;stroke-linecap:round}
.tabs a.on{color:#fff;background:rgba(255,255,255,.26)}
.tabs a.on svg{stroke:#fff}
.dot{position:absolute;top:2px;left:calc(50% + 6px);min-width:18px;height:18px;padding:0 5px;border-radius:9px;background:var(--bad);color:#fff;font-size:11px;font-weight:800;display:grid;place-items:center}
.dot[hidden]{display:none}
.toast{position:fixed;top:calc(78px + env(safe-area-inset-top,0px));left:50%;transform:translateX(-50%);width:calc(100% - 28px);max-width:452px;z-index:40;padding:13px 16px;border-radius:16px;font-weight:700;font-size:14px;background:var(--navy);color:#fff;box-shadow:0 14px 30px -10px rgba(10,111,184,.6);cursor:pointer;transition:opacity .35s;border-left:5px solid var(--ok)}
.toast.error{border-left-color:var(--bad)}
.toast[hidden]{display:none}
.av,.mic{background-size:cover;background-position:center}
:is(.round,.rb,.btn,.infos span,.cam) svg{fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.round svg{width:22px;height:22px}
.rb svg{width:20px;height:20px}
.btn svg{width:18px;height:18px;vertical-align:-3px;margin-right:7px}
.infos svg{width:14px;height:14px;vertical-align:-2px;margin-right:5px}
.cam svg{width:15px;height:15px;stroke:#fff}
[hidden]{display:none!important}
.avpick{position:relative;border:0;background:none;padding:0;cursor:pointer;flex:none;border-radius:50%;display:block}
.bigav{width:84px;height:84px;border-radius:50%;background:linear-gradient(145deg,var(--orange),var(--orange2));display:grid;place-items:center;font-size:32px;font-weight:800;color:#fff;background-size:cover;background-position:center}
.avpick .cam{position:absolute;right:-2px;bottom:-2px;width:28px;height:28px;border-radius:50%;background:var(--deep);display:grid;place-items:center;font-size:13px;border:2px solid #fff}
.accrow{display:flex;align-items:center;gap:16px;margin-bottom:14px}
.accrow b{font-size:20px;display:block}.accrow span{color:var(--muted);font-size:14px}
.field{padding:13px 0;border-top:1px solid var(--line)}
.field small{display:block;color:var(--muted);font-size:12.5px;font-weight:600}
.field div{font-weight:700;word-break:break-word}
.form-grid{display:grid;gap:10px}
.lbl{display:block;font-size:12.5px;font-weight:700;color:var(--muted)}
.lbl .field-in{margin-top:4px}
.field-in{width:100%;padding:13px;border-radius:14px;border:1.5px solid var(--line);font-size:16px;font-weight:600;background:var(--bg);color:var(--ink)}
.hint{display:block;font-size:12px;font-weight:500;margin-top:3px}
@media(prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
</style>
</head>
<body>
<div class="app">
<div class="toast" id="toast" role="status" hidden></div>
<input type="file" id="photoIn" accept="image/*" hidden>

<section class="view on" id="v-home" aria-label="Driver home">
  <div id="map" aria-label="Map"></div>
  <div class="topbar">
    <div class="chipbox"><div class="av" id="av">K</div><div><small id="greet"></small><b id="dname"></b></div></div>
    <div class="earn"><small>Earned today</small><b id="s-earn">₱0</b></div>
    <a class="round" href="rider_dashboard.php" aria-label="Open rider app" title="Rider app"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 17 17 7M8 7h9v9"/></svg></a>
  </div>
  <button type="button" class="round mapbtn" id="locate" aria-label="Center on my location"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/></svg></button>

  <div class="sheet" id="sheet">
    <button type="button" class="grab" id="grab" aria-label="Expand or collapse panel"></button>
    <div class="status" id="duty">
      <div><b id="dutyT">You’re offline</b><small id="dutyS">Tap GO to start receiving rides.</small></div>
      <button type="button" class="go" id="sw" role="switch" aria-checked="false" aria-label="Go online"><span id="goT">GO</span></button>
    </div>
    <div class="sbody">
      <div class="kpis">
        <div class="kpi"><small>Trips today</small><b id="s-trips">0</b></div>
        <div class="kpi"><small>Requests</small><b id="s-req">0</b></div>
        <div class="kpi"><small>Plate</small><b id="plate"></b></div>
      </div>
      <div id="active" aria-live="polite"></div>
      <div class="shead"><h3>Ride requests</h3><span id="reqCount"></span></div>
      <div id="requests" aria-live="polite"></div>
    </div>
  </div>
</section>

<section class="view" id="v-messages" aria-label="Messages">
  <div class="mhead">
    <h1>Messages</h1>
    <button type="button" class="trash" id="clearN" aria-label="Clear notifications" hidden>
      <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/></svg>
    </button>
    <button type="button" class="trash" id="clearChats" aria-label="Delete all chats" title="Delete all chats" hidden>
      <svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/></svg>
    </button>
  </div>
  <div class="seg" role="tablist">
    <button type="button" role="tab" data-seg="chats" class="on">Chats<i class="sd" id="sdChats" hidden></i></button>
    <button type="button" role="tab" data-seg="notifs">Notifications<i class="sd" id="sdNotifs" hidden></i></button>
  </div>
  <div id="mlist"></div>
</section>

<section class="view" id="v-chat" aria-label="Chat">
  <div class="chead">
    <a class="back" href="#messages" aria-label="Back to messages">‹</a>
    <div class="av" id="chatAv">?</div>
    <div><b id="chatName">Passenger</b><small>Your passenger</small></div>
  </div>
  <div class="chat" id="chat"></div>
  <form class="compose" id="chatForm">
    <textarea id="chatText" placeholder="Message your passenger" maxlength="500" aria-label="Message"></textarea>
    <button class="btn" type="submit">Send</button>
  </form>
  <div class="cpad"></div>
</section>

<section class="view" id="v-earnings" aria-label="Earnings">
  <header class="phead"><h1>Earnings</h1><small>Your Sabay income</small></header>
  <div class="pbody">
    <div class="big"><small>Total earned</small><strong id="e-total">₱0</strong>
      <div class="two"><div><small>Paid</small><b id="e-paid">₱0</b></div><div><small>Awaiting payment</small><b id="e-unpaid">₱0</b></div></div></div>
    <div class="panel"><h3>Last 7 days</h3><div class="bars" id="bars"></div></div>
    <div class="panel"><h3>Completed trips</h3><div id="history"></div></div>
  </div>
</section>

<section class="view" id="v-account" aria-label="Account">
  <header class="phead"><h1>Account</h1><small>Your driver profile</small></header>
  <div class="pbody">
    <div class="panel" id="accView">
      <div class="accrow">
        <button type="button" class="avpick" data-act="pickphoto" aria-label="Change profile photo"><div class="bigav js-bigav"></div><span class="cam"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg></span></button>
        <div><b id="a-name"></b><span id="a-sub"></span></div>
      </div>
      <div class="row" style="margin:0 0 8px">
        <button type="button" class="btn ghost grow" data-act="pickphoto">Choose from gallery</button>
        <button type="button" class="btn line js-rm" data-act="rmphoto" hidden>Remove photo</button>
      </div>
      <div class="field"><small>Plate number</small><div id="a-plate"></div></div>
      <div class="field"><small>Email</small><div id="a-email"></div></div>
      <div class="field"><small>Mobile number</small><div id="a-contact"></div></div>
      <button type="button" class="btn" style="width:100%;margin-top:8px" data-act="editprofile">Edit profile</button>
      <a class="btn ghost" style="width:100%;margin-top:8px;text-align:center" href="logout.php">Log out</a>
    </div>
    <form class="panel form-grid" id="accForm" novalidate hidden>
      <h3>Edit profile</h3>
      <div class="accrow" style="margin-bottom:0">
        <button type="button" class="avpick" data-act="pickphoto" aria-label="Change profile photo"><div class="bigav js-bigav"></div><span class="cam"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg></span></button>
        <span>Tap the photo to pick one from your gallery.</span>
      </div>
      <label class="lbl">Full name<input class="field-in" type="text" id="f-name" maxlength="60" autocomplete="name"></label>
      <label class="lbl">Plate number<input class="field-in" type="text" id="f-plate" maxlength="10" autocapitalize="characters" placeholder="ABC 123"></label>
      <label class="lbl">Email<input class="field-in" type="email" id="f-email" maxlength="100" autocomplete="email"></label>
      <label class="lbl">Mobile number<input class="field-in" type="tel" id="f-contact" maxlength="16" autocomplete="tel" placeholder="0917 123 4567"><span class="hint">Passengers can call this number during a ride.</span></label>
      <div class="row"><button class="btn grow" type="submit">Save changes</button><button class="btn ghost grow" type="button" data-act="cancelprofile">Cancel</button></div>
    </form>
  </div>
</section>

<nav class="tabs" aria-label="Main">
  <a href="#home" data-tab="home" class="on"><svg viewBox="0 0 24 24"><path d="M12 21s7-6.2 7-11.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>Rides<span class="dot" id="reqDot" hidden></span></a>
  <a href="#messages" data-tab="messages"><svg viewBox="0 0 24 24"><path d="M4 4h16v13H10l-5 4v-4H4zM8 9h8M8 13h5"/></svg>Messages<span class="dot" id="msgDot" hidden></span></a>
  <a href="#earnings" data-tab="earnings"><svg viewBox="0 0 24 24"><path d="M3 8a2 2 0 0 1 2-2h14v3M3 8v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-8a1 1 0 0 0-1-1H5a2 2 0 0 1-2-1zM16 14.5h2"/></svg>Earnings</a>
  <a href="#account" data-tab="account"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6.5 18c2-4 9-4 11 0"/></svg>Account</a>
</nav>
</div>

<script>
window.SABAY_USER = <?= json_encode(['id'=>(int)$_SESSION['user_id'],'full_name'=>$_SESSION['user_name'] ?? '', 'email'=>$_SESSION['user_email'] ?? '', 'phone'=>$_SESSION['user_phone'] ?? '', 'role'=>$_SESSION['user_role']], JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
</script>
<script>
const KEY = "sabay_app_v1";      /* shared with rider app */
const DKEY = "sabay_driver_v1";
const PKEY = "sabay_driver_profile";   /* read by the rider app (name, plate, photo) */
const ME = { id: String(window.SABAY_USER?.id || "driver"), name: window.SABAY_USER?.full_name || "Driver", plate: "", email: window.SABAY_USER?.email || "", contact: window.SABAY_USER?.phone || "", photo: "" };
try { Object.assign(ME, JSON.parse(localStorage.getItem(PKEY)) || {}); ME.id = String(window.SABAY_USER?.id || ME.id); ME.name = window.SABAY_USER?.full_name || ME.name; ME.email = window.SABAY_USER?.email || ME.email; ME.contact = window.SABAY_USER?.phone || ME.contact; } catch (e) {}
const saveProfile = () => { try { localStorage.setItem(PKEY, JSON.stringify(ME)); } catch (e) {} };
let editing = false;
const empty = () => ({ bookings: [], places: [], messages: [], payments: [], receipts: {}, deleted_message_ids: [], deleted_conversation_ids: [], deleted_notification_ids: [] });
const load = () => {
  try {
    const s = JSON.parse(localStorage.getItem(KEY));
    if (s && Array.isArray(s.bookings)) { s.messages = s.messages || []; s.payments = s.payments || []; return s; }
  } catch (e) {}
  return empty();
};

let S = load(), raw = localStorage.getItem(KEY), online = false, toastTimer, seg = "chats";
const draft = {};
const loadSet = k => { try { return new Set(JSON.parse(localStorage.getItem(k)) || []); } catch (e) { return new Set(); } };
const saveSet = (k, s) => localStorage.setItem(k, JSON.stringify([...s]));
let skipped = loadSet("sabay_driver_skipped");
const NREAD = "sabay_driver_nread", NCLR = "sabay_driver_ncleared";

const $ = id => document.getElementById(id);
const esc = v => String(v ?? "").replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const peso = n => "₱" + Number(n || 0).toLocaleString("en-PH", { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const fmt = s => new Date(s).toLocaleString("en-PH", { month: "short", day: "numeric", hour: "numeric", minute: "2-digit" });
const shortD = s => new Date(s).toLocaleDateString("en-GB", { day: "numeric", month: "short" });
const nextId = arr => arr.reduce((m, x) => Math.max(m, x.id), 0) + 1;
const key = b => b.id + "|" + b.date;
const mine = b => String(b.driver?.id ?? b.driver_id ?? "") === String(ME.id);
const sameDay = (s, d = new Date()) => new Date(s).toDateString() === d.toDateString();
const paid = b => S.payments.find(p => p.bookingId === b.id);
const paymentMethod = b => {
  const p = paid(b);
  return p?.method || b.payment_method || b.paymentMethod || "Not selected";
};
const mins = d => Math.max(0, Math.round((Date.now() - new Date(d)) / 60000));
/* passenger profile photo (saved by the rider app on the same device) */
const photo = () => { try { return JSON.parse(localStorage.getItem("sabay_rider_profile") || "null")?.photo || ""; } catch (e) { return ""; } };
const pStyle = () => { const p = photo(); return p ? ` style="background-image:url('${p}');background-size:cover;background-position:center;color:transparent"` : ""; };

/* ---------- chat + unread ---------- */
const SEEN = "sabay_driver_seen_msg";
let selectedConversationId = "";
const conversationId = b => `CONV-${b.id}-${b.rider_id || "rider"}-${b.driver_id || b.driver?.id || ME.id}`;
const messageId = () => "MSG-" + Date.now().toString(36).toUpperCase() + "-" + Math.random().toString(36).slice(2, 9).toUpperCase();
const messageKey = m => String(m.message_id || `legacy-${m.id || ""}-${m.from || ""}-${m.date || ""}`);
const applyDeletedMessages = () => { const gone = new Set((S.deleted_message_ids || []).map(String)); S.messages = (S.messages || []).filter(m => !gone.has(messageKey(m))); };
applyDeletedMessages();
const conversations = () => {
  const deleted = new Set((S.deleted_conversation_ids || []).map(String));
  return S.bookings
    .filter(b => mine(b) && ["Accepted", "Ongoing"].includes(b.status) && (b.driver_id || b.driver?.id))
    .map(b => ({ booking:b, id:conversationId(b) }))
    .filter(c => !deleted.has(String(c.id)))
    .sort((a,b) => String(b.booking.date).localeCompare(String(a.booking.date)));
};
const selectedConversation = () => conversations().find(c => c.id === selectedConversationId) || conversations()[0] || null;
const chatMsgs = () => { const c = selectedConversation(); return c ? S.messages.filter(m => m.conversation_id === c.id) : []; };
const seenId = () => +localStorage.getItem(SEEN) || 0;
const markSeen = () => localStorage.setItem(SEEN, S.messages.filter(x => x.from === "user" && x.conversation_id === selectedConversation()?.id).reduce((a, x) => Math.max(a, x.id || 0), 0));
const unreadChat = () => S.messages.filter(m => m.from === "user" && conversations().some(c => c.id === m.conversation_id) && m.id > seenId()).length;
if (localStorage.getItem(SEEN) === null) markSeen();
const passengerName = () => selectedConversation()?.booking.passenger || "Passenger";

/* ---------- notifications (built from shared data) ---------- */
function notifs() {
  const a = [], clr = new Set([...(S.deleted_notification_ids || []).map(String), ...loadSet(NCLR)]);
  S.bookings.filter(mine).forEach(b => {
    if (b.status === "Completed") a.push({ id: "done-" + b.id, t: "Trip completed", x: `${b.pickup} to ${b.dest} · ${peso(b.fare)}`, d: b.doneAt || b.date, ic: "check" });
    if (b.status === "Cancelled") a.push({ id: "can-" + b.id, t: "Ride cancelled", x: `${b.passenger || "Passenger"} cancelled ride #${b.id}.`, d: b.date, ic: "x" });
  });
  S.payments.forEach(p => {
    const b = S.bookings.find(x => x.id === p.bookingId);
    if (b && mine(b)) a.push({ id: "pay-" + b.id, t: "Payment received", x: `${peso(b.fare)} via ${p.method || "cash"} for ride #${b.id}`, d: p.date || b.doneAt || b.date, ic: "card" });
  });
  S.bookings.filter(b => b.status === "Pending" && !b.driver).forEach(b =>
    a.push({ id: "req-" + key(b), t: "New ride request", x: `${b.pickup} to ${b.dest}`, d: b.date, ic: "tag" }));
  S.messages.filter(m => m.from !== "user" && m.from !== "rider").forEach(m =>
    a.push({ id: "sup-" + m.id, t: "Sabay support", x: m.text, d: m.date, ic: "tag" }));
  return a.filter(n => !clr.has(n.id)).sort((x, y) => String(y.d).localeCompare(String(x.d)));
}
const unreadNotifs = () => { const r = loadSet(NREAD); return notifs().filter(n => !r.has(n.id)).length; };

const IC = {phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>', chat: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H8l-5 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>', nav: '<svg viewBox="0 0 24 24" aria-hidden="true"><polygon points="3 11 22 2 13 21 11 13 3 11"/></svg>', route: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="19" r="3"/><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15"/><circle cx="18" cy="5" r="3"/></svg>', clock: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>'};
const ICONS = {
  card: '<svg viewBox="0 0 24 24"><path d="M3 6h18a1 1 0 0 1 1 1v2H2V7a1 1 0 0 1 1-1zM2 11h20v6a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1zm3 3v1.5h4V14z"/></svg>',
  tag: '<svg viewBox="0 0 24 24"><path d="M3 12.6V4a1 1 0 0 1 1-1h8.6a1 1 0 0 1 .7.3l7.4 7.4a1 1 0 0 1 0 1.4l-8.6 8.6a1 1 0 0 1-1.4 0l-7.4-7.4a1 1 0 0 1-.3-.7zM7.5 7a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></svg>',
  check: '<svg viewBox="0 0 24 24"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-1.3 14.3-4-4 1.4-1.4 2.6 2.6 5.2-5.2 1.4 1.4z"/></svg>',
  x: '<svg viewBox="0 0 24 24"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm4.2 12.8-1.4 1.4-2.8-2.8-2.8 2.8-1.4-1.4 2.8-2.8-2.8-2.8 1.4-1.4 2.8 2.8 2.8-2.8 1.4 1.4-2.8 2.8z"/></svg>'
};

/* ---------- toast / sound ---------- */
function notify(title, body) {
  if ("Notification" in window && Notification.permission === "granted" && document.hidden) {
    try { new Notification(title, { body }); } catch (e) {}
  }
}
document.addEventListener("click", () => {
  if ("Notification" in window && Notification.permission === "default") Notification.requestPermission();
}, { once: true });

function toast(text, error) {
  const t = $("toast");
  t.textContent = text;
  t.className = "toast" + (error ? " error" : "");
  t.hidden = false;
  t.style.opacity = 1;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.style.opacity = 0; setTimeout(() => t.hidden = true, 350); }, 3500);
}
$("toast").addEventListener("click", () => $("toast").hidden = true);

function beep() {
  try {
    const c = new (window.AudioContext || window.webkitAudioContext)();
    const o = c.createOscillator(), g = c.createGain();
    o.connect(g); g.connect(c.destination);
    o.frequency.value = 880; g.gain.value = .08; o.start();
    setTimeout(() => { o.stop(); c.close(); }, 180);
  } catch (e) {}
  if (navigator.vibrate) navigator.vibrate(200);
}

function mutate(fn) {
  S = load();
  const result = fn(S);
  if (result === false) { render(); return false; }
  localStorage.setItem(KEY, JSON.stringify(S));
  raw = localStorage.getItem(KEY);
  fetch(window.location.pathname + "?action=state", {
    method: "POST", headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ state: S })
  }).then(r => { if (!r.ok) throw new Error("save"); return r.json(); })
    .then(data => { if (!data.ok) throw new Error("save"); return loadFromDatabase(); })
    .catch(() => toast("Could not save changes to the database. Check MySQL and db_connect.php.", true));
  render();
  return true;
}
async function loadFromDatabase() {
  try {
    const r = await fetch(window.location.pathname + "?action=state", { cache: "no-store" });
    if (r.status === 401) { location.href = "index.php"; return; }
    if (!r.ok) throw new Error("load");
    const data = await r.json();
    if (data.ok && data.state) {
      const previousBookings = S.bookings || [];
      const incomingBookings = Array.isArray(data.state.bookings) ? data.state.bookings : [];
      const newlyCancelled = incomingBookings.filter(b => {
        if (!b || b.status !== "Cancelled") return false;
        const old = previousBookings.find(x => String(x.id) === String(b.id));
        const assignedDriver = old?.driver?.id ?? old?.driver_id ?? b.driver?.id ?? b.driver_id ?? "";
        return !!old && String(assignedDriver) === String(ME.id) && old.status !== "Cancelled";
      });
      S = { ...empty(), ...data.state };
      localStorage.setItem(KEY, JSON.stringify(S));
      raw = localStorage.getItem(KEY);
      if (newlyCancelled.length) {
        const b = newlyCancelled[0];
        const alertText = `${b.passenger || "The rider"} cancelled booking #${b.id}.`;
        toast(alertText, true);
        beep();
        notify("Booking cancelled by rider", alertText);
      }
      render();
    }
  } catch (e) { console.warn(e); }
}


/* Driver messages are saved to the shared store so the rider app receives them */
const say = (s, text, booking = null) => {
  const b = booking || s.bookings.find(x => mine(x) && (x.status === "Accepted" || x.status === "Ongoing"));
  if (!b || !["Accepted", "Ongoing"].includes(b.status)) return false;
  const convId = conversationId(b);
  s.messages.push({
    id: nextId(s.messages), message_id: messageId(), conversation_id: convId,
    booking_id: b.id, rider_id: String(b.rider_id || ""), driver_id: String(ME.id),
    from: "rider", name: ME.name, text, date: new Date().toISOString()
  });
  selectedConversationId = convId;
  return true;
};

const myActive = () => S.bookings.find(b => mine(b) && (b.status === "Accepted" || b.status === "Ongoing"));
const requests = () => S.bookings
  .filter(b => b.status === "Pending" && !b.driver && !skipped.has(key(b)))
  .sort((a, b) => b.date.localeCompare(a.date));
const doneTrips = () => S.bookings
  .filter(b => mine(b) && b.status === "Completed")
  .sort((a, b) => (b.doneAt || b.date).localeCompare(a.doneAt || a.date));

const suggest = b => b.km ? Math.max(50, Math.round((40 + b.km * 12) / 5) * 5) : 50;
const distText = b => b.km ? `${b.km.toFixed(1)} km · ${b.mins} min` : "Distance pending";

function mapsLink(b) {
  const toPickup = b.status === "Accepted";
  const p = toPickup ? b.from : b.to;
  const text = toPickup ? b.pickup : b.dest;
  const q = p ? `${p.lat},${p.lng}` : encodeURIComponent(text + ", Occidental Mindoro");
  return "https://www.google.com/maps/search/?api=1&query=" + q;
}

/* ---------- Map ---------- */
const AREA = [[12.15, 119.95], [13.90, 121.35]];
const inArea = p => p.lat >= AREA[0][0] && p.lat <= AREA[1][0] && p.lng >= AREA[0][1] && p.lng <= AREA[1][1];
let map = null, layer = null, meLayer = null, lastFit = "";

if (window.L) {
  map = L.map("map", { maxBounds: AREA, maxBoundsViscosity: 1, minZoom: 9, zoomControl: false }).setView([13.2233, 120.596], 14);
  L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 19, bounds: AREA, attribution: "&copy; OpenStreetMap contributors" }).addTo(map);
  layer = L.layerGroup().addTo(map);
  meLayer = L.layerGroup().addTo(map);
  map.on("locationfound", e => {
    if (!inArea(e.latlng)) return toast("Sabay is available in Occidental Mindoro only.", true);
    meLayer.clearLayers();
    L.marker(e.latlng, { icon: L.divIcon({ className: "", html: '<div class="me-dot"></div>', iconSize: [16, 16], iconAnchor: [8, 8] }) }).addTo(meLayer);
    map.setView(e.latlng, 16);
  });
  map.on("locationerror", () => toast("Could not get your location.", true));
} else {
  $("map").textContent = "Map needs an internet connection.";
}
$("locate").addEventListener("click", () => map && map.locate());

const pin = (p, cls, label) => L.marker([p.lat, p.lng], {
  icon: L.divIcon({ className: "", html: `<div class="pin ${cls}"><span>${label}</span></div>`, iconSize: [34, 34], iconAnchor: [6, 34] })
});
const chip = (p, label) => L.marker([p.lat, p.lng], {
  icon: L.divIcon({ className: "", html: `<div class="fare-chip">${label}</div>`, iconSize: null, iconAnchor: [20, 14] })
});

function drawMap(a, reqs) {
  if (!map) return;
  layer.clearLayers();
  const pts = [];
  let fitKey = "";
  if (a) {
    if (a.from) { pin(a.from, "p", "P").addTo(layer); pts.push(a.from); }
    if (a.to) { pin(a.to, "d", "D").addTo(layer); pts.push(a.to); }
    if (a.from && a.to) L.polyline([a.from, a.to], { color: "#0A6FB8", weight: 5, dashArray: "8 8" }).addTo(layer);
    fitKey = "a" + a.id + a.status;
  } else {
    reqs.forEach(b => { if (b.from) { chip(b.from, peso(suggest(b))).addTo(layer); pts.push(b.from); } });
    fitKey = "r" + reqs.map(key).join();
  }
  fitKey += "|" + pts.length;
  if (pts.length && fitKey !== lastFit) {
    lastFit = fitKey;
    const h = $("sheet").offsetHeight + 100;
    map.fitBounds(pts.map(p => [p.lat, p.lng]), { paddingTopLeft: [50, 90], paddingBottomRight: [50, h], maxZoom: 16 });
  }
}

/* ---------- Online / offline ---------- */
function beat() {
  localStorage.setItem(DKEY, JSON.stringify({ online, ts: Date.now(), id: ME.id, name: ME.name, plate: ME.plate }));
}
setInterval(() => { if (online) beat(); }, 2000);
window.addEventListener("pagehide", () => { online = false; beat(); });

$("sw").addEventListener("click", () => {
  if (online && myActive()) return toast("Finish your current trip before going offline.", true);
  online = !online;
  beat();
  render();
  toast(online ? "You’re online. Waiting for requests…" : "You’re offline.");
  if (online && requests().length) beep();
});

$("grab").addEventListener("click", () => {
  $("sheet").classList.toggle("min");
  setTimeout(() => map && map.invalidateSize(), 50);
});

/* ---------- Display ---------- */
const tl = (pick, dest) => `
  <div class="tl">
    <div><small>Pickup</small>${esc(pick)}</div>
    <div class="d"><small>Drop-off</small>${esc(dest)}</div>
  </div>`;

function renderMessages() {
  const unC = unreadChat(), list = notifs(), rd = loadSet(NREAD);
  const unN = list.filter(n => !rd.has(n.id)).length;

  document.querySelectorAll("[data-seg]").forEach(b => b.classList.toggle("on", b.dataset.seg === seg));
  $("sdChats").hidden = !unC;
  $("sdNotifs").hidden = !unN;
  $("clearN").hidden = !(seg === "notifs" && list.length);
  $("clearChats").hidden = !(seg === "chats" && conversations().length);
  $("msgDot").hidden = !(unC + unN);
  $("msgDot").textContent = unC + unN;

  if (seg === "chats") {
    const chats = conversations();
    if (!chats.length) {
      $("mlist").innerHTML = '<div class="mempty">No chats yet.<br>Accept a ride to start chatting with your passenger.</div>';
      return;
    }
    $("mlist").innerHTML = chats.map(c => {
      const msgs = S.messages.filter(m => m.conversation_id === c.id);
      const last = msgs[msgs.length - 1];
      const name = c.booking.passenger || "Passenger";
      const unread = msgs.some(m => m.from === "user" && m.id > seenId());
      const prev = last ? (last.from === "rider" ? "You: " : "") + last.text : `Ride #${c.booking.id} · Start conversation`;
      return `<div class="mrow ${unread ? "un" : ""}" data-go="chat" data-conv="${esc(c.id)}" role="group" tabindex="0">
        <div class="mic"${pStyle()}>${photo() ? "" : esc(name[0].toUpperCase())}</div>
        <div class="mtx"><div class="mt"><b>${esc(name)} · Ride #${esc(c.booking.id)}</b>${last ? `<span>${shortD(last.date)}</span>` : ""}</div>
        <div class="mp"><p>${esc(prev)}</p>${unread ? '<i class="rd"></i>' : ""}</div></div>
        <button type="button" class="item-delete" data-delete-conversation="${esc(c.id)}" aria-label="Delete chat with ${esc(name)}" title="Delete chat">Delete</button></div>`;
    }).join("");
  } else {
    $("mlist").innerHTML = list.length ? list.map(n => {
      const un = !rd.has(n.id);
      return `
      <div class="mrow ${un ? "un" : ""}" data-nid="${esc(n.id)}">
        <div class="mic">${ICONS[n.ic] || ICONS.tag}</div>
        <div class="mtx">
          <div class="mt"><b>${esc(n.t)}</b><span>${shortD(n.d)}</span></div>
          <div class="mp"><p>${esc(n.x)}</p>${un ? '<i class="rd"></i>' : ""}</div>
        </div>
        <button type="button" class="item-delete" data-delete-notification="${esc(n.id)}" aria-label="Delete notification: ${esc(n.t)}" title="Delete notification">Delete</button>
      </div>`;
    }).join("") : '<div class="mempty">No notifications.</div>';
  }
}

function renderChat() {
  const conversation = selectedConversation();
  const pName = passengerName() || "Passenger";
  const ph = photo();
  $("chatAv").textContent = ph ? "" : pName[0].toUpperCase();
  $("chatAv").style.backgroundImage = ph ? `url('${ph}')` : "";
  $("chatAv").style.backgroundSize = "cover";
  $("chatAv").style.backgroundPosition = "center";
  $("chatName").textContent = conversation ? `${pName} · Ride #${conversation.booking.id}` : pName;
  const msgs = chatMsgs();
  $("chat").innerHTML = msgs.length
    ? msgs.map(m => `
      <div class="bubble ${m.from === "rider" ? "me" : ""}">
        <div>${esc(m.text)}</div>
        <small>${m.from === "rider" ? "You" : esc(m.name || pName)} · ${fmt(m.date)}</small>
        <button type="button" class="chat-delete" data-delete-message="${esc(messageKey(m))}" aria-label="Delete message" title="Delete message">Delete</button>
      </div>`).join("")
    : '<div class="empty">No messages yet. Say hi.</div>';
  $("chat").scrollTop = $("chat").scrollHeight;
}

function render() {
  const h = new Date().getHours();
  $("greet").textContent = h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening";
  $("dname").textContent = ME.name;
  const ini = (ME.name.replace(/^Kuya\s+/i, "")[0] || "D").toUpperCase();
  $("av").textContent = ME.photo ? "" : ini;
  $("av").style.backgroundImage = ME.photo ? `url("${ME.photo}")` : "";
  document.querySelectorAll(".js-bigav").forEach(n => { n.textContent = ME.photo ? "" : ini; n.style.backgroundImage = ME.photo ? `url("${ME.photo}")` : ""; });
  document.querySelectorAll(".js-rm").forEach(n => n.hidden = !ME.photo);
  $("a-name").textContent = ME.name;
  $("a-sub").textContent = "Driver · " + ME.plate;
  $("a-plate").textContent = ME.plate;
  $("a-email").textContent = ME.email;
  $("a-contact").textContent = ME.contact;
  $("accView").hidden = editing;
  $("accForm").hidden = !editing;
  $("plate").textContent = ME.plate;

  $("sw").setAttribute("aria-checked", online);
  $("sw").setAttribute("aria-label", online ? "Go offline" : "Go online");
  $("goT").textContent = online ? "STOP" : "GO";
  $("duty").classList.toggle("on", online);
  $("dutyT").textContent = online ? "You’re online" : "You’re offline";
  $("dutyS").textContent = online ? "Passengers can see you and send requests." : "Tap GO to start receiving rides.";

  const done = doneTrips();
  const today = done.filter(b => sameDay(b.doneAt || b.date));
  const reqs = online ? requests() : [];

  $("s-earn").textContent = peso(today.reduce((n, b) => n + b.fare, 0));
  $("s-trips").textContent = today.length;
  $("s-req").textContent = reqs.length;
  $("reqCount").textContent = reqs.length ? reqs.length + " waiting" : "";
  $("reqDot").hidden = !reqs.length;
  $("reqDot").textContent = reqs.length;

  const a = myActive();

  if (!(a && document.activeElement && document.activeElement.id === "fareIn")) {
    if (!a) {
      $("active").innerHTML = "";
    } else {
      const ongoing = a.status === "Ongoing";
      const fareVal = draft[a.id] ?? (a.fare > 0 ? a.fare : suggest(a));
      $("active").innerHTML = `
        <div class="trip-card">
          <div class="trip-top">
            <span class="stage">${ongoing ? "On trip" : "Heading to pickup"}</span>
            <span class="fare-big">${peso(ongoing ? fareVal : suggest(a))}</span>
          </div>
          <div class="pax">
            <div class="av"${pStyle()}>${esc((a.passenger || "P")[0])}</div>
            <div class="n"><b>${esc(a.passenger || "Passenger")}</b><small>Passenger · #${a.id}</small></div>
            ${a.phone ? `<a class="rb" href="tel:${esc(a.phone.replace(/\s/g, ""))}" aria-label="Call passenger">${IC.phone}</a>` : ""}
            <a class="rb" href="#chat" aria-label="Message passenger">${IC.chat}</a>
          </div>
          ${tl(a.pickup, a.dest)}
          <div class="infos">
            <span>${IC.route}${distText(a)}</span>
            <span>Payment: ${esc(paymentMethod(a))}</span>
            ${a.schedule ? `<span>${IC.clock}${fmt(a.schedule)}</span>` : ""}
          </div>
          <div class="row"><a class="btn ghost grow" href="${mapsLink(a)}" target="_blank" rel="noopener" data-act="navigate" data-id="${a.id}">${IC.nav}Navigate</a></div>
          ${ongoing
            ? `<div class="fare-in">₱<input type="number" id="fareIn" min="1" max="5000" step="5" value="${fareVal}" aria-label="Fare in pesos"></div>
               <div class="row"><button class="btn ok grow" data-act="complete" data-id="${a.id}">Complete trip</button></div>`
            : `<div class="row"><button class="btn grow" data-act="start" data-id="${a.id}">Picked up · Start trip</button></div>
               <div class="row"><button class="btn line grow" data-act="release" data-id="${a.id}">Release ride</button></div>`}
        </div>`;
    }
  }

  $("requests").innerHTML = !online
    ? '<div class="empty">You’re offline. Tap GO to see ride requests.</div>'
    : !reqs.length
      ? '<div class="empty">No requests right now. New rides pop up here instantly.</div>'
      : reqs.map(b => `
        <article class="rq">
          <div class="rq-top">
            <span class="est">${peso(suggest(b))}</span>
            <small>${distText(b)}<br>${mins(b.date)} min ago</small>
          </div>
          ${tl(b.pickup, b.dest)}
          <div class="meta">${esc(b.passenger || "Passenger")} · #${b.id}</div>
          <div class="meta">Payment method: <b>${esc(paymentMethod(b))}</b></div>
          ${b.schedule ? `<span class="tag" style="margin-top:6px">Scheduled ${fmt(b.schedule)}</span>` : ""}
          <div class="row">
            <button class="btn grow" data-act="accept" data-id="${b.id}"${a ? " disabled style='opacity:.5'" : ""}>Accept ride</button>
            <button class="btn ghost" data-act="skip" data-id="${b.id}">Skip</button>
          </div>
        </article>`).join("");

  drawMap(a, reqs);

  if (location.hash === "#chat") markSeen();
  renderMessages();
  if (location.hash === "#chat") renderChat();

  const tot = done.reduce((n, b) => n + b.fare, 0);
  const pd = done.filter(paid).reduce((n, b) => n + b.fare, 0);
  $("e-total").textContent = peso(tot);
  $("e-paid").textContent = peso(pd);
  $("e-unpaid").textContent = peso(tot - pd);

  const days = [...Array(7)].map((_, i) => { const d = new Date(); d.setDate(d.getDate() - (6 - i)); return d; });
  const sums = days.map(d => done.filter(b => sameDay(b.doneAt || b.date, d)).reduce((n, b) => n + b.fare, 0));
  const max = Math.max(1, ...sums);
  $("bars").innerHTML = days.map((d, i) => `
    <div class="bar${i === 6 ? " today" : ""}" title="${peso(sums[i])}">
      <i style="height:${sums[i] ? Math.max(8, sums[i] / max * 100) : 0}%"></i>
      <small>${d.toLocaleDateString("en-PH", { weekday: "short" }).slice(0, 3)}</small>
    </div>`).join("");

  $("history").innerHTML = done.length
    ? done.map(b => {
        const p = paid(b);
        return `
          <div class="trip">
            <div>
              <div class="where">${esc(b.pickup)} <span>to</span> ${esc(b.dest)}</div>
              <div class="meta">#${b.id} · ${fmt(b.doneAt || b.date)}</div>
            </div>
            <div class="trip-side">
              <div class="fare">${peso(b.fare)}</div>
              <span class="tag ${p ? "ok" : ""}">${p ? "Paid · " + esc(p.method) : "Awaiting payment"}</span>
            </div>
          </div>`;
      }).join("")
    : '<div class="empty">Completed trips will show up here.</div>';
}

/* ---------- Messages interactions ---------- */
document.querySelectorAll("[data-seg]").forEach(b => b.addEventListener("click", () => { seg = b.dataset.seg; renderMessages(); }));

$("mlist").addEventListener("click", e => {
  const deleteChat = e.target.closest("[data-delete-conversation]");
  if (deleteChat) {
    e.stopPropagation();
    const id = String(deleteChat.dataset.deleteConversation || "");
    if (!id || !confirm("Delete this chat? Its messages will be removed from both rider and driver dashboards.")) return;
    mutate(state => {
      state.deleted_conversation_ids = Array.isArray(state.deleted_conversation_ids) ? state.deleted_conversation_ids : [];
      if (!state.deleted_conversation_ids.includes(id)) state.deleted_conversation_ids.push(id);
      state.deleted_message_ids = Array.isArray(state.deleted_message_ids) ? state.deleted_message_ids : [];
      const related = (state.messages || []).filter(m => String(m.conversation_id) === id);
      related.forEach(m => {
        const mid = messageKey(m);
        if (!state.deleted_message_ids.includes(mid)) state.deleted_message_ids.push(mid);
      });
      state.messages = (state.messages || []).filter(m => String(m.conversation_id) !== id);
    });
    renderMessages();
    return;
  }
  const deleteNotification = e.target.closest("[data-delete-notification]");
  if (deleteNotification) {
    e.stopPropagation();
    const id = String(deleteNotification.dataset.deleteNotification || "");
    if (!id || !confirm("Delete this notification?")) return;
    mutate(state => {
      state.deleted_notification_ids = Array.isArray(state.deleted_notification_ids) ? state.deleted_notification_ids : [];
      if (!state.deleted_notification_ids.map(String).includes(id)) state.deleted_notification_ids.push(id);
    });
    renderMessages();
    return;
  }
  const row = e.target.closest(".mrow");
  if (!row) return;
  if (row.dataset.go === "chat") { selectedConversationId = row.dataset.conv || ""; markSeen(); location.hash = "#chat"; renderChat(); return; }
  if (row.dataset.nid) {
    const r = loadSet(NREAD); r.add(row.dataset.nid); saveSet(NREAD, r);
    renderMessages();
  }
});
$("mlist").addEventListener("keydown", e => {
  if ((e.key === "Enter" || e.key === " ") && e.target.dataset.go === "chat") { e.preventDefault(); selectedConversationId = e.target.dataset.conv || ""; markSeen(); location.hash = "#chat"; renderChat(); }
});

$("clearN").addEventListener("click", () => {
  if (!confirm("Clear all notifications?")) return;
  const ids = notifs().map(n => String(n.id));
  mutate(state => {
    state.deleted_notification_ids = Array.isArray(state.deleted_notification_ids) ? state.deleted_notification_ids : [];
    ids.forEach(id => {
      if (!state.deleted_notification_ids.map(String).includes(id)) state.deleted_notification_ids.push(id);
    });
  });
  renderMessages();
});

$("clearChats").addEventListener("click", () => {
  if (!conversations().length && !(S.messages || []).length) return;
  if (!confirm("Delete all chats? Messages will be removed from both rider and driver dashboards.")) return;
  mutate(s => {
    s.deleted_message_ids = Array.isArray(s.deleted_message_ids) ? s.deleted_message_ids : [];
    s.deleted_conversation_ids = Array.isArray(s.deleted_conversation_ids) ? s.deleted_conversation_ids : [];
    for (const c of conversations()) {
      const id = String(c.id);
      if (!s.deleted_conversation_ids.includes(id)) s.deleted_conversation_ids.push(id);
    }
    for (const m of (s.messages || [])) {
      const id = messageKey(m);
      if (!s.deleted_message_ids.includes(id)) s.deleted_message_ids.push(id);
    }
    s.messages = [];
  });
  renderMessages();
});

/* Preserve fare while typing */
document.addEventListener("input", e => {
  if (e.target.id === "fareIn") {
    const a = myActive();
    if (a) draft[a.id] = e.target.value;
  }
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
    ME.photo = c.toDataURL("image/jpeg", .82);
    saveProfile();
    render();
    toast("Profile photo updated.");
  };
  img.onerror = () => { URL.revokeObjectURL(url); toast("Could not read that image.", true); };
  img.src = url;
});

/* Edit driver profile */
$("accForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const name = $("f-name").value.trim().replace(/\s+/g, " ");
  const plate = $("f-plate").value.trim().toUpperCase().replace(/\s+/g, " ");
  const email = $("f-email").value.trim();
  const contact = $("f-contact").value.trim();
  const digits = contact.replace(/[\s\-()]/g, "");
  if (name.length < 2) return toast("Enter your full name.", true);
  if (!/^[A-Z0-9][A-Z0-9 \-]{2,9}$/.test(plate)) return toast("Enter a valid plate number, e.g. ABC 123.", true);
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return toast("Enter a valid email address.", true);
  if (!/^(\+?63|0)9\d{9}$/.test(digits)) return toast("Enter a valid mobile number, e.g. 0917 123 4567.", true);
  Object.assign(ME, { name, plate, email, contact });
  saveProfile();
  beat();
  editing = false;
  /* keep the passenger's ride card up to date */
  mutate(s => {
    s.bookings.filter(b => mine(b) && (b.status === "Accepted" || b.status === "Ongoing"))
      .forEach(b => { b.driver = { ...b.driver, name, plate, phone: contact };
      b.driver_name = name; b.driver_plate = plate; b.driver_phone = contact; });
  });
  toast("Profile updated.");
});

/* ---------- Driver actions ---------- */
document.addEventListener("click", ev => {
  const btn = ev.target.closest("[data-act]");
  if (!btn) return;
  const id = +btn.dataset.id;

  switch (btn.dataset.act) {
    case "pickphoto":
      $("photoIn").click();
      break;

    case "rmphoto":
      ME.photo = "";
      saveProfile();
      render();
      toast("Profile photo removed.");
      break;

    case "editprofile":
      $("f-name").value = ME.name;
      $("f-plate").value = ME.plate;
      $("f-email").value = ME.email;
      $("f-contact").value = ME.contact;
      editing = true;
      render();
      $("f-name").focus();
      break;

    case "cancelprofile":
      editing = false;
      render();
      break;

    case "navigate": {
      /* let the link open Maps, then tell the passenger once per stage */
      const cur = S.bookings.find(x => x.id === id && mine(x));
      if (cur && !(cur.navSent && cur.navSent[cur.status])) {
        setTimeout(() => mutate(s => {
          const b = s.bookings.find(x => x.id === id && mine(x));
          if (!b || (b.navSent && b.navSent[b.status])) return false;
          b.navSent = { ...(b.navSent || {}), [b.status]: true };
          say(s, b.status === "Accepted"
            ? `Hi${b.passenger ? " " + b.passenger : ""}! I'm currently on my way to pick you up at ${b.pickup}. ${ME.name} · ${ME.plate}`
            : `We're currently on our way to ${b.dest}. Sit tight!`, b);
        }), 60);
      }
      break;
    }

    case "accept":
      if (!online) return toast("Go online first.", true);
      if (myActive()) return toast("Finish your current trip first.", true);
      if (mutate(s => {
        const b = s.bookings.find(x => x.id === id);
        if (!b || b.status !== "Pending" || b.driver) { toast("That ride is no longer available.", true); return false; }
        Object.assign(b, {
          status: "Accepted",
          driver: { id: ME.id, name: ME.name, plate: ME.plate, phone: ME.contact },
          driver_id: ME.id, driver_name: ME.name, driver_plate: ME.plate, driver_phone: ME.contact,
          since: Date.now()
        });
      })) toast("Ride accepted. Head to the pickup.");
      break;

    case "skip": {
      const b = S.bookings.find(x => x.id === id);
      if (b) { skipped.add(key(b)); saveSet("sabay_driver_skipped", skipped); }
      render();
      break;
    }

    case "start":
      if (mutate(s => {
        const b = s.bookings.find(x => x.id === id && mine(x));
        if (!b || b.status !== "Accepted") return false;
        b.status = "Ongoing"; b.since = Date.now();
        say(s, `I've picked you up. We're now heading to ${b.dest}.`, b);
      })) toast("Trip started.");
      break;

    case "release":
      if (!confirm("Release this ride? It goes back to the request list.")) return;
      mutate(s => {
        const b = s.bookings.find(x => x.id === id && mine(x));
        if (!b || b.status !== "Accepted") return false;
        skipped.add(key(b)); saveSet("sabay_driver_skipped", skipped);
        b.status = "Pending";
        b.released_at = Date.now();
        delete b.driver; delete b.driver_id; delete b.driver_name;
        delete b.driver_plate; delete b.driver_phone;
        delete b.since; delete b.navSent;
        say(s, `Sorry, I had to release your ride. We're finding you another driver. – ${ME.name}`, b);
      });
      toast("Ride released.");
      break;

    case "complete": {
      const fare = Math.round(+$("fareIn").value);
      if (!fare || fare < 1 || fare > 5000) return toast("Enter a fare between ₱1 and ₱5,000.", true);
      if (mutate(s => {
        const b = s.bookings.find(x => x.id === id && mine(x));
        if (!b || b.status !== "Ongoing") return false;
        b.status = "Completed"; b.fare = fare; b.doneAt = new Date().toISOString();
        say(s, `Trip completed. Total fare: ${peso(fare)}. Salamat po!`, b);
      })) { delete draft[id]; toast("Trip completed. " + peso(fare) + " earned."); }
      break;
    }
  }
});

/* Delete a chat message for both rider and driver */
$("chat").addEventListener("click", e => {
  const button = e.target.closest("[data-delete-message]");
  if (!button) return;
  const id = String(button.dataset.deleteMessage || "");
  if (!id) return;
  if (!confirm("Delete this message? It will be removed from both chat dashboards.")) return;
  mutate(s => {
    s.deleted_message_ids = Array.isArray(s.deleted_message_ids) ? s.deleted_message_ids : [];
    if (!s.deleted_message_ids.includes(id)) s.deleted_message_ids.push(id);
    s.messages = (s.messages || []).filter(m => messageKey(m) !== id);
  });
  renderChat();
});

/* Send message to rider */
$("chatForm").addEventListener("submit", ev => {
  ev.preventDefault();
  const text = $("chatText").value.trim();
  if (!text) return toast("Type a message first.", true);
  const conversation = selectedConversation();
  if (!conversation || !["Accepted", "Ongoing"].includes(conversation.booking.status)) return toast("You can message the rider after the ride is accepted.", true);
  mutate(s => {
    s.deleted_conversation_ids = (s.deleted_conversation_ids || []).filter(id => String(id) !== String(conversation.id));
    say(s, text, s.bookings.find(b => b.id === conversation.booking.id && mine(b)));
  });
  $("chatForm").reset();
});
$("chatText").addEventListener("keydown", e => {
  if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); $("chatForm").requestSubmit(); }
});

/* ---------- Live sync with rider app ---------- */
function sync() {
  const cur = localStorage.getItem(KEY);
  if (cur === raw) return;
  raw = cur;
  const before = myActive();
  const seen = new Set(requests().map(key));
  const msgs = S.messages.length;
  S = load();

  if (online && requests().some(b => !seen.has(key(b)))) { beep(); toast("New ride request!"); }

  if (before) {
    const now = S.bookings.find(b => b.id === before.id);
    if (now && now.status === "Cancelled") toast("The passenger cancelled this ride.", true);
  }

  const last = S.messages[S.messages.length - 1];
  if (S.messages.length > msgs && last && last.from === "user" && conversations().some(c => c.id === last.conversation_id)) {
    if (location.hash === "#chat") {
      markSeen();
    } else {
      const who = last.name || passengerName() || "Passenger";
      toast(who + ": " + last.text.slice(0, 60));
      beep();
      notify("New message from " + who, last.text);
    }
  }
  render();
}
window.addEventListener("storage", e => { if (e.key === KEY) sync(); if (e.key === "sabay_rider_profile") render(); });
setInterval(sync, 1000);
setInterval(loadFromDatabase, 3000);
loadFromDatabase();
setInterval(render, 30000);

/* ---------- Navigation ---------- */
const views = ["home", "messages", "chat", "earnings", "account"];
function show() {
  let t = location.hash.replace("#", "");
  if (!views.includes(t)) t = "home";
  if (t !== "account" && editing) { editing = false; render(); }
  views.forEach(n => $("v-" + n).classList.toggle("on", n === t));
  const tabOf = t === "chat" ? "messages" : t;
  document.querySelectorAll("[data-tab]").forEach(a => a.classList.toggle("on", a.dataset.tab === tabOf));
  if (t === "chat") { markSeen(); render(); $("chat").scrollTop = $("chat").scrollHeight; }
  else window.scrollTo(0, 0);
  if (t === "messages") render();
  if (t === "home" && map) setTimeout(() => map.invalidateSize(), 50);
}
window.addEventListener("hashchange", show);
render();
show();
</script>
</body>
</html>