# Integration tests

These tests call the controllers the way the plugin's routes do, against the stand-ins for
osTicket's classes in `tests/bootstrap.php` (no web server, no database). For tests against a
real osTicket see `tests/Smoke`.

| File | Covers |
|---|---|
| `CreateTicketWithDepartmentTest.php` | ticket creation with `departmentId` |
| `GetTicketEndpointTest.php` | `GET /tickets/{number}`: lookup by number only, thread entries, optional fields |
| `UpdateTicketEndpointTest.php` | `PATCH`/`PUT /tickets/{number}`: validation of department, status, topic, priority, SLA, staff and parent |
| `DeleteTicketEndpointTest.php` | `DELETE /tickets/{number}` |
| `SearchTicketEndpointTest.php` | `GET /tickets/search`: filters, sorting, pagination |
| `TicketStatsEndpointTest.php` | `GET /tickets/stats`: totals, departments, staff |
| `AttachmentMetadataTest.php` | attachment metadata in thread entries |
| `SubticketWorkflowTest.php` | create link, list, get parent and unlink across the subticket endpoints |
| `SubticketPluginUnavailableTest.php` | the subticket endpoints while the Subticket Manager plugin is missing or inactive |

## Running

```bash
composer test:integration   # only these tests
composer test               # all unit and integration tests
composer test:coverage      # with a coverage report
```

No PHP on the host: run PHPUnit in a `php:8.3-cli` container, see CONTRIBUTING.md.

## Things the tests pin down

- **Lookup by number only.** A ticket is found with `Ticket::lookupByNumber()`. An unknown or
  mistyped number returns 404; it must never fall back to the internal ID and hit another ticket.
- **`ThreadEntry` has no `getFormat()`.** Calling it fails; the body object carries the format.
- **Parent tickets.** The client sends the ticket *number*; the controller converts it to the
  internal ID, which is what `setPid()` expects.
- **Permissions.** A key without the permission of an endpoint gets 403; a missing or invalid key
  gets 401.
- **Validation.** Unknown objects return 404, inactive departments, topics, SLAs and agents return
  400, and a ticket cannot be its own parent.

## Changing a controller

1. Extend or adjust the tests first and see them fail.
2. Change the code until they pass.
3. Refactor with the green tests as a safety net.
