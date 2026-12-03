<?php
// Opisy OAuth dla Claude (RFC 9728 i RFC 8414). nginx kieruje tu /.well-known/oauth-protected-resource*
// i /.well-known/oauth-authorization-server* (vhost panel.smartmeble.pl, 2026-12-03).
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../lib/mcp_oauth.php';
header('Access-Control-Allow-Origin: *');
$b = oauth_baza();
if (($_GET['typ'] ?? '') === 'oauth-protected-resource') {
  oauth_json(['resource' => oauth_zasob(), 'authorization_servers' => [$b], 'bearer_methods_supported' => ['header'],
    'scopes_supported' => ['panel'], 'resource_name' => 'Panel SMART MEBLE – grafik']);
}
oauth_json([
  'issuer' => $b,
  'authorization_endpoint' => $b . '/backend/api/oauth_authorize.php',
  'token_endpoint' => $b . '/backend/api/oauth_token.php',
  'registration_endpoint' => $b . '/backend/api/oauth_register.php',
  'response_types_supported' => ['code'],
  'grant_types_supported' => ['authorization_code', 'refresh_token'],
  'code_challenge_methods_supported' => ['S256'],
  'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
  'scopes_supported' => ['panel'],
]);
