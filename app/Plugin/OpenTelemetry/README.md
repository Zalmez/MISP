# OpenTelemetry plugin

Exports traces, logs and metrics of MISP over OTLP. Optional: without the
OpenTelemetry PHP API on the include path the plugin and `TraceTool` do
nothing.

## What is exported

- A server span per web request, named `<METHOD> /<controller>/<action>`
  once the request reached an action, and `<METHOD>` alone otherwise.
- Histograms `http.server.request.duration` (s) and
  `misp.request.memory.peak` (By), per method, route, scheme and status code.
- Every CakeLog message as a log record carrying the trace and span id.
- A client span per outgoing HTTP request of `CurlClient`, one for each
  redirect that MISP follows itself.
- The trace continues into background jobs, cake commands and child
  processes (`TraceTool`); a command that fails ends its span as an error.
- With `open-telemetry/opentelemetry-auto-pdo`: a client span per PDO call.

## Requirements

The packages are not in `app/composer.json`. Install them where PHP's
autoloader finds them; the Aspire development image keeps them in
`/opt/otel` and loads them with `auto_prepend_file`
(`build/aspire/otel-prepend.php`).

- `open-telemetry/sdk` (tested with 1.20) and
  `open-telemetry/exporter-otlp` (1.8)
- a PSR-18 HTTP client with PSR-17 factories, for example
  `symfony/http-client` and `nyholm/psr7`. A second copy of Guzzle next to
  the one in `app/Vendor` breaks both.
- optional: `open-telemetry/opentelemetry-auto-pdo` (0.6), which needs the
  `opentelemetry` PHP extension; the `protobuf` extension for speed
- `register_argc_argv = Off` for the web server. `On` is what PHP uses
  without a `php.ini`, and the SDK then exports the query string of every
  request as the resource attribute `process.command`.

## Configuration

Environment variables of the web server and of the workers:

```
OTEL_PHP_AUTOLOAD_ENABLED=true          # also loads this plugin
OTEL_SERVICE_NAME=misp
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
OTEL_EXPORTER_OTLP_TIMEOUT=2000         # ms; see "Cost" below
OTEL_TRACES_EXPORTER=otlp               # same for METRICS and LOGS
OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta
OTEL_PROPAGATORS=tracecontext
```

`OTEL_PHP_AUTOLOAD_ENABLED` may be set in `php.ini` instead. Without the
plugin the SDK still loads, and every SQL statement becomes a trace of its
own. `app/Config/bootstrap.php` of an existing install needs the block that
loads the plugin from `bootstrap.default.php`, added by hand.

`Plugin.OpenTelemetry_trust_traceparent` in `app/Config/config.php` (or
`MISP_SETTING_Plugin__OpenTelemetry_trust_traceparent=true` in the
environment) continues the trace an incoming `traceparent` header names.
It is not a server setting: `setSetting` and the settings page do not know
it. Off by default: the header arrives before the caller is authenticated,
so the request starts a trace of its own with a link to the caller's.

## Command line and workers

Set `OTEL_TRACES_SAMPLER=parentbased_always_off` for the command line, as
the development image does: a cake command or a job is then traced only when
it inherits `TRACEPARENT` from a traced request, and a worker does not export
each of its queries as a trace. `OTEL_PHP_LOGS_PROCESSOR=simple` sends a log
record when it is written; a worker never reaches the end at which a batch
would be sent. To trace one command by hand:
`TRACEPARENT=00-<32 hex>-<16 hex>-01 app/Console/cake ...`

## Cost

Exports run in the PHP process, at the end of each request and also while
it runs: once 512 spans are queued (`OTEL_BSP_MAX_EXPORT_BATCH_SIZE`) or
`OTEL_BSP_SCHEDULE_DELAY` has passed. Traces, metrics and logs are sent
one after the other, and each send waits up to `OTEL_EXPORTER_OTLP_TIMEOUT`
for a collector that does not answer. Under FPM the response is sent before
the exports at the end of the request; under mod_php the connection stays
open until they are done. A span per SQL statement is a noticeable share of
a request that runs thousands of them.

## Privacy

Telemetry leaves MISP: send it only to a backend that may hold the data.

- `db.query.text` is the complete SQL. CakePHP 2 inlines values, so e-mail
  addresses, attribute values and parts of keys are in it.
- `url.path` keeps numeric ids and UUIDs; every other argument is replaced
  by `{redacted}`. The span does not carry the query string.
- `user_agent.original` and the name of the host are recorded.
- Log records carry what MISP logs, as it is. For a request that ends in
  an exception that is the requested URL with its query string, the e-mail
  address of the user, the client address and the text of the exception.
- The span of a request that ends in an uncaught error names the class of
  the error and where it was thrown, not its message.
- An outgoing request carries `traceparent` to the remote server. Its
  `url.full` is kept without credentials, query string and path segments
  that look like a key. URLs in the message of a recorded error are
  shortened the same way.
