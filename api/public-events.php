<?php
$rows = $pdo->query(
    EVENT_SQL . " WHERE e.status = 'published' ORDER BY e.start_at, e.event_id LIMIT 100"
)->fetchAll();

send_json(array_map('event_json', $rows));
