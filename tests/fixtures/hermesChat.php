<?php
/** Loopback-only chat fixture for Live install. No prompt or credential is logged. */
if (PHP_SAPI !== 'cli-server' || $_SERVER['REQUEST_URI'] !== '/v1/chat/completions') {
    http_response_code(404);
    exit;
}
$request = json_decode(file_get_contents('php://input'), true);
if (empty($request['messages']) || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-key') {
    http_response_code(400);
    exit;
}
$base = ['id' => 'chatcmpl-test', 'created' => time(), 'model' => 'fixture'];
$answer = ['role' => 'assistant', 'content' => 'HarnessReady'];
if (!empty($request['stream'])) {
    header('Content-Type: text/event-stream');
    foreach ([[$answer, null], [new stdClass(), 'stop']] as list($delta, $reason)) {
        $choice = ['index' => 0, 'delta' => $delta, 'finish_reason' => $reason];
        echo 'data: ' . json_encode($base + ['object' => 'chat.completion.chunk', 'choices' => [$choice]]) . "\n\n";
    }
    echo "data: [DONE]\n\n";
} else {
    header('Content-Type: application/json');
    $choice = ['index' => 0, 'message' => $answer, 'finish_reason' => 'stop'];
    echo json_encode($base + ['object' => 'chat.completion', 'choices' => [$choice]]);
}
