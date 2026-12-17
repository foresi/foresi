# Error pages: what a failed request shows

Nobody sees the framework's error page in production. `Foresi\Ui\Error\ErrorPages` renders Foresi's
own page for every failed request of a browser.

## The rule

1. **Say what happened and what to do next, never what failed inside.** No exception message, no
   stack trace. The wording follows the GOV.UK Design System's
   [page not found](https://design-system.service.gov.uk/patterns/page-not-found-pages/),
   [there is a problem with the service](https://design-system.service.gov.uk/patterns/problem-with-the-service-pages/)
   and [service unavailable](https://design-system.service.gov.uk/patterns/service-unavailable-pages/)
   patterns: 404 and 410 "Page not found", 403 "You do not have access to this page", 429 "Too many
   requests", 503 "Sorry, the service is unavailable", any other 5xx "Sorry, there is a problem with
   the service", and any other status a generic page with its code.
2. **A server error gives a reference.** 5xx pages show the request's reference, which every log
   record of the request carries as `extra.request_id` (`Shared\Infrastructure\Logging\RequestId`),
   for the person to send to whoever runs Foresi.
3. **One way on.** A primary `Ui:Button` to the start: the dashboard when signed in, Foresi (and so
   the sign-in) otherwise.
4. **The frame.** A signed-in person gets 404 and 403 inside the app shell, with the navigation to
   go on from. Every other page uses the plain frame of the sign-in pages, which reads nothing from
   the database, the session or a module, so it renders when the request failed because of one of
   them. A page that fails to render falls back to the plain frame, and that to the framework's page.
   An address no route matches fails before the sign-in is read, so it always gets the plain frame.
5. **Machines get JSON.** The REST API and MCP keep their problem documents, and so does any request
   that does not ask for HTML. Debug mode keeps the framework's page with the exception; preview a
   page in development at `/_error/404`. Without the Ui module the core shows the framework's page.

The texts are `error_page.*` in Ui's translations; `tests/Ui/ErrorPagesTest.php` runs the kernel
without debug, as production does.
