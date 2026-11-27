# Encryption keys: what protects what, and what to do if one is lost

Written for whoever runs the SiteVaulta server. Read this before changing `.env`, rebuilding the
server, or restoring the platform itself from a backup.

## The chain

```
backup archive (.zip)
   └── locked with AES-256 ZIP encryption
       using the passphrase typed into the backup policy
           └── that passphrase is stored in backup_policies.encryption_passphrase
               └── encrypted at rest with Laravel's APP_KEY (.env)
```

Two separate secrets, doing two different jobs:

| Secret | Where it lives | What it unlocks |
|---|---|---|
| **The policy passphrase** | Chosen by the customer, stored in the database | One policy's archives |
| **`APP_KEY`** | `.env` on the server, nowhere else | Every stored passphrase, and every stored credential |

Each policy has its own passphrase, so one customer's archives are not readable with another's. There
is no single key that opens all archives directly.

## What `APP_KEY` actually protects

Everything the platform holds on a customer's behalf is encrypted at rest with it:

- backup policy passphrases (`backup_policies.encryption_passphrase`)
- storage credentials, including Google Drive refresh tokens (`storage_connections.credentials`)
- server SSH/cPanel credentials (`server_connections.file_credentials`)
- database credentials (`server_connections.db_credentials`)

## If `APP_KEY` is lost

Be precise about this, because it is often overstated.

**What breaks:** the platform can no longer read any stored passphrase or credential. Scheduled
backups fail, storage connections stop working, and the platform cannot decrypt or restore any
archive. Every server and storage connection must be re-entered by hand.

**What does *not* break:** the archives themselves. They are ordinary AES-256 ZIP files. A customer
who knows their own passphrase can still open any archive with 7-Zip, WinRAR or
`unzip -P '<passphrase>' archive.zip`, with no help from SiteVaulta.

So losing `APP_KEY` is an outage and a credential-re-entry job, not the destruction of customer data —
**provided customers know their own passphrases.** Most will not have written them down, which is why
the policy form says so plainly.

## If a customer loses their passphrase

The platform still holds it (that is what makes scheduled backups and one-click restore possible), so
it can still decrypt and restore for them. It cannot be shown back to them in plain text from the UI
by design; recovering it is a deliberate operator action against the database.

If `APP_KEY` is lost **and** the customer has forgotten their passphrase, that policy's archives
cannot be opened by anyone. That is the only combination that loses data.

## Looking after `APP_KEY`

1. **Copy it somewhere outside the server, today.** A password manager entry, or a sealed note in a
   safe. Anywhere that survives the server being destroyed.
2. **Never commit it.** `.env` is gitignored; keep it that way.
3. **Never run `php artisan key:generate` on a server that holds data.** It silently replaces the key
   and everything above becomes unreadable. There is no undo.
4. When moving to a new server, copy `.env` across *before* the first `php artisan migrate`.
5. When restoring the platform itself from a backup, restore `.env` alongside the database. A database
   without its matching `APP_KEY` is a database of unreadable secrets.

## Checking you can still read what you hold

This reports whether the stored secrets decrypt with the current key. Run it after any `.env` change:

```bash
php artisan tinker --execute='
  $ok = 0; $bad = 0;
  foreach (App\Models\StorageConnection::all() as $c) {
    try { $c->credentials; $ok++; } catch (\Throwable) { $bad++; }
  }
  foreach (App\Models\ServerConnection::all() as $c) {
    try { $c->file_credentials; $c->db_credentials; $ok++; } catch (\Throwable) { $bad++; }
  }
  echo "readable: {$ok}  unreadable: {$bad}" . PHP_EOL;
'
```

`unreadable` above zero means the key in `.env` is not the key those rows were written with. Stop and
restore the correct `.env` before doing anything else.

## Known limitation, and what would remove it

SiteVaulta stores customer passphrases, so SiteVaulta can decrypt customer backups. Anyone with both
the database and `.env` can read any customer's archives. This is the trade for unattended scheduled
backups and one-click restore.

Removing it means the customer holding a key the platform never sees: they generate a keypair, the
platform encrypts each archive's random key with their **public** key, and restoring requires their
**private** key. The platform could then never read customer data — at the cost of no fully automatic
restore, and no recovery at all if the customer loses their key. This was considered and deliberately
deferred; see the roadmap.
