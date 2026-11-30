<?php
# Run with PHP 7.4 and php-cgi on PATH: php etherpad/quals/pad-response.php
chdir(__DIR__ . '/..');
$proxy = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($proxy, false);

# Run the renderer against the given sequence of Etherpad HTTP responses.
function render($responses) {
  global $proxy, $address;
  $cgi = proc_open(['php-cgi', '-d', 'display_errors=0'],
    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
  fwrite($pipes[0], "<?php
    stream_context_set_default(['http' => ['proxy' => 'tcp://$address']]);
    \$_REQUEST['pad'] = 'foo';
    require 'exengine.php';");
  fclose($pipes[0]);

  foreach ($responses as $response) {
    $client = stream_socket_accept($proxy, 5);
    while (rtrim(fgets($client)) !== '') {} # consume the request headers
    fwrite($client, "HTTP/1.0 $response");
    fclose($client);
  }
  $output = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  if (proc_close($cgi) !== 0) throw new Exception('php-cgi failed');
  return explode("\r\n\r\n", $output, 2);
}

$redirect = "302 Found\r\nLocation: http://padm.us/p/foo/export/txt\r\n\r\n";
$missing = "404 Not Found\r\n\r\nupstream diagnostic";
foreach ([[$missing], [$redirect, $missing]] as $responses) {
  [$headers, $body] = render($responses);
  if (!preg_match('/^Status: 404\b/m', $headers) || trim($body) !== '404') {
    throw new Exception("Expected a simple 404 for a missing pad, received:\n$headers\n$body");
  }
}

[$headers, $body] = render(["200 OK\r\n\r\nBEGIN_MAGIC[Title]\nA **published** pad.\nEND_MAGIC"]);
if (strpos($headers, 'Status: 404') !== false || strpos($body, '<strong>published</strong>') === false) {
  throw new Exception('Expected an existing pad to render');
}

[$headers, $body] = render(["503 Service Unavailable\r\n\r\nupstream diagnostic"]);
if (strpos($headers, 'Status: 404') !== false || strpos($body, 'upstream diagnostic') !== false) {
  throw new Exception('An upstream outage must stay distinct from a missing pad and hide upstream details');
}
