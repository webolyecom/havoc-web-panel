-- WireGuard VPN devices (Add-ons > WireGuard). The device's private key is kept encrypted so its configuration and QR
-- code can be shown again; the server's own key never leaves /etc/wireguard.
CREATE TABLE IF NOT EXISTS wg_peers (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  ip TEXT NOT NULL UNIQUE,
  public_key TEXT NOT NULL UNIQUE,
  private_enc TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
