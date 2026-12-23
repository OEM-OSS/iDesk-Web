# iDesk Web admin API

Use `https://your-console.example/api/v1` for automation. The console's
[route list](../routes/api.php) specifies methods and permissions. The
[admin controllers](../app/Http/Controllers/AdminApi/) define the accepted
fields, filters and response formats.

## Create a token

Open Settings → Security → API Tokens and create a token for one integration. For the
inventory example, grant read access to devices and leave other resources
at `none`. Set an expiry and copy the full token when it appears. Store it
in your secret manager. The token list only displays a short prefix.

New tokens start with `idk_`. Existing `cdk_` tokens remain valid until
revoked or expired. Do not edit the prefix. The server verifies the complete
token against its stored digest. To rotate a token, provision and verify
a replacement before revoking the previous one. Client sign-in tokens are
separate from these admin tokens.

## List devices

Supply the console origin without a trailing slash as `IDESK_URL` and the
full token as `IDESK_TOKEN` in a protected environment. This read-only
example passes the authorization header to curl through standard input.

```sh
printf 'Authorization: Bearer %s\n' "$IDESK_TOKEN" | \
  curl --silent --show-error --fail-with-body --header @- \
    --header 'Accept: application/json' \
    "$IDESK_URL/api/v1/devices?page=1&page_size=10"
```

A successful list response includes `code` (zero), `data` (an array),
`message`, `current`, `total` and `total_pages`. Increase `page` until
`current` reaches `total_pages`. The default page size is 50 and the maximum
is 200. Filter by `id`, `name`, `user`, `group`, `device_group` or `offline_days`.
The `id` filter searches the connection ID (`rustdesk_id`). For a single
record use `GET /api/v1/devices/{device}` with the numeric database `id`
returned by the list. Device inventory can contain private addresses and
account details.

## Permissions

The token creator must remain active and retain permission to manage
tokens. At issuance the requested permissions are capped at the creator's
levels. Use `r` for reads and `rw` for reads and writes. The paths below
are relative to `/api/v1`.

| Resource | Example read paths | Write operations |
| --- | --- | --- |
| `device` | `/devices`, `/devices/{device}` | Assign, enable, disable or delete devices |
| `user` | `/users`, `/users/{user}` | Create, enable, disable, sign out or delete users |
| `group` | `/user-groups`, `/device-groups` | Edit groups and memberships |
| `address_book` | `/address-books`, `/address-books/{addressBook}/peers` | Edit books, peers, tags and rules |
| `audit` | `/audits/conn`, `/audits/file`, `/audits/alarm`, `/audits/console` | Read only. Console audit requires `rw` |

The owner's current console permissions and record visibility also apply.
A delegated creator can manage a newly created empty device group. Existing
groups require a separate grant. With `remove_from_address_books=true`,
deleting a device removes entries only from books the operator can edit.

When a user group grants access to shared address books, a delegated
operator can change membership only if they can manage the rules of every
affected book. Both the operator and their token need `address_book:rw`,
and the operator needs full access to each book. Existing device group
restrictions also apply.

An add-only grant can allow `POST /address-books/{addressBook}/peers`
for selected shared books without granting general read or edit access.

Check the HTTP status before processing the response. A `401` indicates an
authentication problem, including an expired token or inactive owner. For
`403`, check the resource and level. For `422`, check the submitted fields.
The admin group has a 120-requests-per-minute throttle. On `429`, respect
`Retry-After` before trying again.
