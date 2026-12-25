# Subticket API Endpoints

API endpoints for managing parent-child relationships between tickets (subtickets).

## Requirements

- API key with the `can_manage_subtickets` permission; get parent and list children also need `can_read_tickets`; create link and unlink need only `can_manage_subtickets`
- [Subticket Manager Plugin](https://github.com/markus-michalski/osticket-subticket-manager) installed and active

## Endpoints

### 1. GET Parent Ticket

Returns the parent ticket of a child ticket.

**URL:** `GET /api/tickets/{child_number}/parent.json`

**Response (parent exists):**
```json
{
  "parent": {
    "ticket_id": 100,
    "number": "ABC100",
    "subject": "Parent Ticket",
    "status": "Open"
  }
}
```

**Response (no parent):**
```json
{
  "parent": null
}
```

**Error Codes:**
- `400` - Invalid ticket ID
- `403` - API key not authorized
- `404` - Child ticket not found
- `500` - Subticket plugin not available (with this message)

---

### 2. GET Children List

Returns all child tickets of a parent ticket.

**URL:** `GET /api/tickets/{parent_number}/subtickets.json`

**Response (with children):**
```json
{
  "children": [
    {
      "ticket_id": 123,
      "number": "ABC123",
      "subject": "Child Ticket 1",
      "status": "Open"
    },
    {
      "ticket_id": 124,
      "number": "ABC124",
      "subject": "Child Ticket 2",
      "status": "Closed"
    }
  ]
}
```

**Response (no children):**
```json
{
  "children": []
}
```

**Error Codes:**
- `400` - Invalid ticket ID
- `403` - API key not authorized
- `404` - Parent ticket not found
- `500` - Subticket plugin not available (with this message)

---

### 3. POST Create Link

Creates a parent-child relationship between two tickets.

**URL:** `POST /api/tickets/{parent_number}/subtickets.json`

**Request Body:**
```json
{
  "childId": "781259"
}
```

**Response:**
```json
{
  "success": true,
  "message": "Subticket relationship created successfully",
  "parent": {
    "ticket_id": 100,
    "number": "ABC100",
    "subject": "Parent Ticket",
    "status": "Open"
  },
  "child": {
    "ticket_id": 200,
    "number": "ABC200",
    "subject": "Child Ticket",
    "status": "Open"
  }
}
```

**Error Codes:**
- `400` - Invalid ticket IDs or self-link attempt
- `403` - API key not authorized
- `404` - Parent or child ticket not found
- `422` - Child already has a parent, one of the tickets is merged, or the link would create a loop
- `500` - Subticket plugin not available (with this message)

**Validation:**
- Parent and child must not be the same ticket
- The child must not have a parent yet
- Neither ticket may be merged (Subticket Manager up to 2.1.1 still links a merged parent; `parentTicketNumber` on ticket create and update refuses it with every release, unless it names the parent the ticket already has)
- The link must not create a loop (Subticket Manager up to 2.1.1 checks 10 levels only)
- Both tickets must exist

---

### 4. DELETE Unlink Child

Removes the parent-child relationship of a child ticket.

**URL:** `DELETE /api/tickets/{child_number}/parent.json`

**Alternative:** `POST` with the form field `_method=DELETE` if the client cannot send `DELETE`.

No request body.

**Response:**
```json
{
  "success": true,
  "message": "Subticket relationship removed successfully",
  "child": {
    "ticket_id": 200,
    "number": "ABC200",
    "subject": "Child Ticket",
    "status": "Open"
  }
}
```

**Error Codes:**
- `400` - Invalid child ticket ID
- `403` - API key not authorized
- `404` - Child ticket not found or child has no parent
- `422` - Child was merged into another ticket (Subticket Manager after 2.1.1; earlier releases unlink it)
- `500` - Subticket plugin not available (with this message)

---

## Examples

### cURL

```bash
# Get Parent
curl -X GET "https://your-osticket.com/api/tickets/781259/parent.json" \
  -H "X-API-Key: YOUR_API_KEY"

# Get Children
curl -X GET "https://your-osticket.com/api/tickets/781258/subtickets.json" \
  -H "X-API-Key: YOUR_API_KEY"

# Create Link
curl -X POST "https://your-osticket.com/api/tickets/781258/subtickets.json" \
  -H "X-API-Key: YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"childId": "781259"}'

# Unlink Child
curl -X DELETE "https://your-osticket.com/api/tickets/781259/parent.json" \
  -H "X-API-Key: YOUR_API_KEY"
```

### PHP

```php
<?php
$apiKey = 'YOUR_API_KEY';
$apiUrl = 'https://your-osticket.com/api';

// Create Link
$ch = curl_init("$apiUrl/tickets/781258/subtickets.json");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        "X-API-Key: $apiKey",
        "Content-Type: application/json"
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'childId' => '781259'
    ])
]);
$response = curl_exec($ch);
$result = json_decode($response, true);

if ($result['success']) {
    echo "Link created: {$result['parent']['number']} → {$result['child']['number']}";
}
```

### JavaScript (Fetch API)

```javascript
// Get Children
fetch('https://your-osticket.com/api/tickets/781258/subtickets.json', {
  headers: {
    'X-API-Key': 'YOUR_API_KEY'
  }
})
.then(response => response.json())
.then(data => {
  console.log(`Parent has ${data.children.length} children`);
  data.children.forEach(child => {
    console.log(`- ${child.number}: ${child.subject}`);
  });
});

// Unlink Child
fetch('https://your-osticket.com/api/tickets/781259/parent.json', {
  method: 'DELETE',
  headers: {
    'X-API-Key': 'YOUR_API_KEY'
  }
})
.then(response => response.json())
.then(data => {
  if (data.success) {
    console.log('Unlinked:', data.child.number);
  }
});
```

## Workflow example

```bash
# 1. Create the parent ticket
parent=$(curl -X POST "$apiUrl/tickets.json" \
  -H "X-API-Key: $apiKey" \
  -d '...')

# 2. Create the child ticket
child=$(curl -X POST "$apiUrl/tickets.json" \
  -H "X-API-Key: $apiKey" \
  -d '...')

# 3. Link the tickets
curl -X POST "$apiUrl/tickets/$parent/subtickets.json" \
  -H "X-API-Key: $apiKey" \
  -H "Content-Type: application/json" \
  -d "{\"childId\": \"$child\"}"

# 4. Check the children
curl -X GET "$apiUrl/tickets/$parent/subtickets.json" \
  -H "X-API-Key: $apiKey"

# 5. Check the parent
curl -X GET "$apiUrl/tickets/$child/parent.json" \
  -H "X-API-Key: $apiKey"

# 6. Remove the link
curl -X DELETE "$apiUrl/tickets/$child/parent.json" \
  -H "X-API-Key: $apiKey"
```

## XML format

All endpoints answer in XML for URLs ending in `.xml`; for example:

```bash
curl -X GET "https://your-osticket.com/api/tickets/781258/subtickets.xml" \
  -H "X-API-Key: YOUR_API_KEY"
```

**Response:**
```xml
<?xml version="1.0"?>
<response>
  <children>
    <item name="0">
      <ticket_id>123</ticket_id>
      <number>ABC123</number>
      <subject>Child Ticket 1</subject>
      <status>Open</status>
    </item>
  </children>
</response>
```

## Rate Limiting

⚠️ **Note:** The plugin does not limit the request rate. For production, limit it in the web server (for example with Nginx `limit_req`).

## Security

- **API key:** sent in the `X-API-Key` header
- **Permissions:** `can_manage_subtickets` required (plus `can_read_tickets` for get parent and list children)
- **Input validation:** every ticket number is validated
- **JSON decoding:** a body that is not valid JSON is answered with `400`
- **XML output:** element content is escaped

## Troubleshooting

### "Subticket plugin not available or not active" (500)

**Cause:** the Subticket Manager plugin is not installed or not active

**Fix:**
1. Install the plugin: https://github.com/markus-michalski/osticket-subticket-manager
2. Enable it: Admin Panel → Manage → Plugins
3. Check with `GET /api/tickets/{ticket_number}/parent.json`

### 403 Forbidden

**Cause:** the API key lacks the `can_manage_subtickets` permission, or `can_read_tickets` on get parent or list children

**Fix:**
1. Admin Panel → Manage → API Keys
2. Edit the API key
3. Tick "Manage Subtickets" (and "Read Tickets")
4. Save

### "Child already has a different parent" (422)

**Cause:** the child ticket is already linked to another parent

**Fix:**
1. Unlink it first: `DELETE /api/tickets/{child_number}/parent.json`
2. Then link it again: `POST /api/tickets/{parent_number}/subtickets.json`

### "Merged tickets cannot be linked" / "Merged tickets cannot be unlinked" (422)

**Cause:** osTicket merged the ticket. It keeps the messages of a merged ticket in its parent, so the connection must not change.

**Fix:** none; use a ticket that is not merged. `parentTicketNumber` cannot put back a merged ticket that was moved or unlinked earlier either.

### "Link would create a loop" (422)

**Cause:** the parent ticket is already below the child ticket in the hierarchy

## Support

- GitHub Issues: https://github.com/markus-michalski/osticket-api-endpoints/issues
- Ticket System: #904125
