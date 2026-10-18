<?php
declare(strict_types=1);

$voteKey = '4f9c2a1e-8b7d-4c3e-9f10-123456789abc';

/** ブラウザから届く JSON と同じ形にする */
function vote_body(string $json): mixed
{
    return json_decode($json, true);
}

test('parseVoteRequest: 複数団体への分配を受け付ける', static function () use ($voteKey) {
    $body = vote_body('{"idempotencyKey":"' . $voteKey . '","allocations":[{"organizationId":1,"count":2},{"organizationId":2,"count":1}]}');
    expect_same($body, parse_vote_request($body));
});

foreach ([
    'キーが短い' => '{"idempotencyKey":"short","allocations":[{"organizationId":1,"count":1}]}',
    '分配が空' => '{"idempotencyKey":"KEY","allocations":[]}',
    '0 票' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":1,"count":0}]}',
    'マイナス' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":1,"count":-1}]}',
    '小数' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":1,"count":1.5}]}',
    '団体 ID が文字列' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":"1","count":1}]}',
    '同じ団体が 2 回' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":1,"count":1},{"organizationId":1,"count":1}]}',
    '票数が多すぎる' => '{"idempotencyKey":"KEY","allocations":[{"organizationId":1,"count":10001}]}',
    '分配がオブジェクト' => '{"idempotencyKey":"KEY","allocations":{"a":{"organizationId":1,"count":1}}}',
    'キーに改行' => '{"idempotencyKey":"KEY\n","allocations":[{"organizationId":1,"count":1}]}',
    'null' => 'null',
    '配列' => '[]',
] as $label => $json) {
    test("parseVoteRequest: 不正なリクエストを拒否（{$label}）", static function () use ($voteKey, $json) {
        expect_same(null, parse_vote_request(vote_body(str_replace('KEY', $voteKey, $json))));
    });
}
