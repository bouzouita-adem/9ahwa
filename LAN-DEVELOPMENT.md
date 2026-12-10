# Local and LAN development

The Vite apps bind to `127.0.0.1` by default. API requests use relative
`/api` URLs and each app proxies them to Laravel on the same development
computer. Keep this default for local testing.

**Development-only security warning:** The LAN commands below use plain HTTP.
Wi-Fi trust does not encrypt passwords, PINs, session tokens, or API traffic.
Use synthetic accounts and data only; never enter real restaurant credentials
or customer/financial information over this connection. Production access
requires HTTPS with a valid certificate.

For a phone on a trusted Wi-Fi network, bind the development servers to that
computer's Wi-Fi IPv4 address. This limits the listeners to that interface.
Do not use `0.0.0.0`, add Vite `allowedHosts` entries, or change Windows
Firewall rules for this workflow. LAN development is not offline
synchronization.

## Local-only mode

Open three PowerShell terminals from the repository root.

Laravel:

```powershell
cd .\backend
php artisan serve --host=127.0.0.1 --port=8000
```

Client menu:

```powershell
cd .\client-app
Remove-Item Env:RESTOFLOW_DEV_HOST -ErrorAction SilentlyContinue
Remove-Item Env:RESTOFLOW_API_HOST -ErrorAction SilentlyContinue
npm run dev
```

Business app:

```powershell
cd .\business-app
Remove-Item Env:RESTOFLOW_DEV_HOST -ErrorAction SilentlyContinue
Remove-Item Env:RESTOFLOW_API_HOST -ErrorAction SilentlyContinue
Remove-Item Env:VITE_CLIENT_APP_URL -ErrorAction SilentlyContinue
npm run dev
```

Open the business app at `http://127.0.0.1:5174`. Its QR menu defaults to
`http://127.0.0.1:5173`.

## Trusted Wi-Fi LAN mode

On the development computer, find the IPv4 address assigned to its Wi-Fi
adapter. Replace `Wi-Fi` below if Windows shows a different interface name.
Do not use a public-facing address.

```powershell
$lanIp = (Get-NetIPAddress -InterfaceAlias 'Wi-Fi' -AddressFamily IPv4 |
  Where-Object { $_.IPAddress -notlike '169.254.*' -and $_.IPAddress -ne '127.0.0.1' } |
  Select-Object -First 1 -ExpandProperty IPAddress)
$lanIp
```

Use that same address in three PowerShell terminals. Start Laravel first.
Replace `REPLACE_WITH_WIFI_IPV4` with the value printed above.

Laravel API:

```powershell
$lanIp = 'REPLACE_WITH_WIFI_IPV4'
$env:CORS_ALLOWED_ORIGINS = "http://127.0.0.1:5173,http://127.0.0.1:5174,http://${lanIp}:5173,http://${lanIp}:5174"
cd .\backend
php artisan serve --host $lanIp --port 8000
```

Client menu:

```powershell
$lanIp = 'REPLACE_WITH_WIFI_IPV4'
$env:RESTOFLOW_DEV_HOST = $lanIp
$env:RESTOFLOW_API_HOST = $lanIp
cd .\client-app
npm run dev
```

Business app and QR URL:

```powershell
$lanIp = 'REPLACE_WITH_WIFI_IPV4'
$env:RESTOFLOW_DEV_HOST = $lanIp
$env:RESTOFLOW_API_HOST = $lanIp
$env:VITE_CLIENT_APP_URL = "http://${lanIp}:5173"
cd .\business-app
npm run dev
```

The phone can open `http://<Wi-Fi-IPv4>:5173` for the client menu. Open
`http://<Wi-Fi-IPv4>:5174` on the development computer, then use **QR Code**
to generate a menu link that points to the phone-reachable client URL. Both
Vite apps proxy `/api` to Laravel at `127.0.0.1:8000` from the development
computer in local-only mode. In LAN mode, the proxy targets the same explicit
Wi-Fi IPv4 address that Laravel binds to, so the phone does not need a separate
API base URL.

The Laravel CORS allowlist contains only the explicitly listed local and LAN
origins. Vite does not enable arbitrary allowed hosts. The LAN IP must remain
stable while the servers are running. Stop all three development servers with
`Ctrl+C` when finished. These commands do not change firewall rules.

To inspect Laravel CORS responses directly from the development computer,
replace `REPLACE_WITH_WIFI_IPV4` in these commands with the same Wi-Fi address:

```powershell
$lanIp = 'REPLACE_WITH_WIFI_IPV4'
curl.exe -i -H "Origin: http://${lanIp}:5173" "http://${lanIp}:8000/api/health"
curl.exe -i -H 'Origin: http://unapproved.example' "http://${lanIp}:8000/api/health"
curl.exe -i -X OPTIONS -H "Origin: http://${lanIp}:5173" -H 'Access-Control-Request-Method: POST' -H 'Access-Control-Request-Headers: authorization,content-type' "http://${lanIp}:8000/api/business/employees/1/reset-password"
curl.exe -i -X OPTIONS -H 'Origin: http://unapproved.example' -H 'Access-Control-Request-Method: POST' "http://${lanIp}:8000/api/business/employees/1/reset-password"
```

Approved requests should include the matching
`Access-Control-Allow-Origin` header. Unapproved requests should not. The
preflight requests do not execute the password-reset endpoint.
