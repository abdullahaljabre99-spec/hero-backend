<?php

test('an unknown api route returns a consistent json 404 payload', function () {
    $response = $this->getJson('/api/this-route-does-not-exist');

    $response->assertStatus(404);
    $response->assertJsonStructure(['message', 'errors', 'request_id']);
});

test('an unauthenticated request to a protected api route is rejected with a consistent json 401 payload', function () {
    $response = $this->getJson('/api/user');

    $response->assertStatus(401);
    $response->assertJsonStructure(['message', 'errors', 'request_id']);
});

test('every response carries a request id header', function () {
    $response = $this->getJson('/api/this-route-does-not-exist');

    $response->assertHeader('X-Request-Id');
});
