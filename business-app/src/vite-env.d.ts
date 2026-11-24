/// <reference types="vite/client" />

interface ImportMetaEnv {
  /**
   * Base URL of the client-facing menu app (served to restaurant customers).
   * Used to build QR code links for dining tables.
   * Example: http://127.0.0.1:5173  |  http://192.168.1.50:5173  |  https://menu.restoflow.tn
   */
  readonly VITE_CLIENT_APP_URL?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
