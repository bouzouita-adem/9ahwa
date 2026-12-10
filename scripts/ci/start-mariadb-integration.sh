#!/usr/bin/env bash
set -euo pipefail

if [[ "${GITHUB_ACTIONS:-}" != "true" ]]; then
  echo "This helper runs only inside an ephemeral GitHub Actions job." >&2
  exit 1
fi

for tool in docker openssl ss; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "Required CI tool is unavailable: $tool" >&2
    exit 1
  fi
done

if ss -H -ltn 'sport = :3306' | grep -q .; then
  echo "Loopback port 3306 is already occupied; no container was started." >&2
  exit 1
fi

root_password="$(openssl rand -hex 32)"
migrator_password="$(openssl rand -hex 32)"
runtime_password="$(openssl rand -hex 32)"
container_name="restoflow-pack11-mariadb-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}"
env_file="$RUNNER_TEMP/restoflow-mariadb-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}.env"
umask 077
trap 'rm -f "$env_file"' EXIT

printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_ROOT_HOST=127.0.0.1\nMARIADB_DATABASE=restoflow_v3_integration_test\n' \
  "$root_password" > "$env_file"
chmod 600 "$env_file"

echo "::add-mask::$root_password"
echo "::add-mask::$migrator_password"
echo "::add-mask::$runtime_password"
{
  printf 'RF_CI_ROOT_PASSWORD=%s\n' "$root_password"
  printf 'RF_CI_MIGRATOR_PASSWORD=%s\n' "$migrator_password"
  printf 'RF_CI_RUNTIME_PASSWORD=%s\n' "$runtime_password"
} >> "$GITHUB_ENV"

container_id="$(docker run --detach \
  --name "$container_name" \
  --network host \
  --env-file "$env_file" \
  --health-cmd='healthcheck.sh --connect --innodb_initialized' \
  --health-interval=3s \
  --health-timeout=5s \
  --health-retries=20 \
  mariadb:11.4.10 \
  --bind-address=127.0.0.1 --port=3306 --skip-name-resolve)"
printf 'RF_CI_DB_CONTAINER_ID=%s\n' "$container_id" >> "$GITHUB_ENV"
rm -f "$env_file"

for _ in $(seq 1 60); do
  health="$(docker inspect --format='{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$container_id" 2>/dev/null || true)"
  if [[ "$health" == "healthy" ]]; then
    echo "Disposable MariaDB 11.4.10 is healthy on loopback port 3306."
    exit 0
  fi
  if [[ "$health" == "none" || "$health" == "unhealthy" ]]; then
    break
  fi
  sleep 2
done

echo "Disposable MariaDB did not become healthy; migration and test steps must not run." >&2
exit 1
