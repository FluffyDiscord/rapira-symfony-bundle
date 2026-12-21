#!/usr/bin/env bash
# End-to-end integration tests (IT-101..IT-112) for the Rapira bundle. Builds the integration
# image, then drives the real Rapira binary over HTTP and gRPC and asserts behaviour. Requires
# docker, curl and python3 on the host; the code under test runs entirely inside the container,
# and grpcurl runs from its own image.
set -u

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
IMAGE="rapira-bundle-integration"
PORT="${RAPIRA_IT_PORT:-8300}"
BASE="http://127.0.0.1:${PORT}"
CID=""
PASS=0
FAIL=0

log()  { printf '\n\033[1m%s\033[0m\n' "$*"; }
ok()   { printf '  \033[32mPASS\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad()  { printf '  \033[31mFAIL\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }

cleanup() { [ -n "$CID" ] && docker rm -f "$CID" >/dev/null 2>&1; CID=""; }
trap cleanup EXIT

start() {
    cleanup
    CID=$(docker run -d -p "127.0.0.1:${PORT}:8000" "$@" "$IMAGE")
}

wait_health() {
    for _ in $(seq 1 40); do
        code=$(curl -s -o /dev/null -w '%{http_code}' "${BASE}/health" 2>/dev/null || true)
        [ "$code" = "201" ] && return 0
        sleep 0.25
    done
    return 1
}

log "Building integration image"
if ! docker build -q -f "$ROOT/tests/docker/integration.Dockerfile" -t "$IMAGE" "$ROOT" >/dev/null; then
    echo "image build failed"; exit 1
fi

# ---------------------------------------------------------------------------
log "IT-101  dispatcher boots, serves N requests on one worker, env precedence"
start -e RAPIRA_TEST_MARKER=from-env-runtime
if wait_health; then
    grep -q 'rapira dispatcher worker started' <(docker logs "$CID" 2>&1) && ok "logged dispatcher worker start" || bad "no dispatcher worker-start log line"

    for _ in 1 2 3; do curl -s -o /dev/null "${BASE}/" || true; done

    codes=""; instances=""
    for _ in $(seq 1 200); do
        resp=$(curl -s -w '\n%{http_code}' "${BASE}/")
        code=$(printf '%s' "$resp" | tail -1)
        # 000 is a client/connection-level transient (no HTTP response); retry once so the
        # assertion only fails on a real HTTP error, which is what a worker crash produces.
        [ "$code" = "000" ] && code=$(curl -s -o /dev/null -w '%{http_code}' "${BASE}/")
        codes="${codes}${code} "
        instances="${instances}$(printf '%s' "$resp" | head -1 | sed -n 's/.*instance=\([0-9a-f]*\).*/\1/p') "
    done
    offending=$(echo "$codes" | tr ' ' '\n' | grep -v '^200$' | grep -v '^$' | sort | uniq -c | tr '\n' ' ')
    [ -z "$offending" ] && ok "200 sequential requests all 200" || bad "non-200 responses: ${offending}"
    distinct_instances=$(echo "$instances" | tr ' ' '\n' | sort -u | grep -c '[0-9a-f]' || true)
    [ "$distinct_instances" = "1" ] && ok "served by one app instance" || bad "expected 1 app instance, saw $distinct_instances"

    marker=$(curl -s "${BASE}/" | sed -n 's/.*marker=\([^ ]*\).*/\1/p')
    [ "$marker" = "from-env-runtime" ] && ok "docker -e value wins over .env.local.php (EGPCS)" || bad "marker was '$marker', expected from-env-runtime"

    worker=$(curl -s "${BASE}/" | sed -n 's/.*worker=\([01]\).*/\1/p')
    [ "$worker" = "1" ] && ok "kernel.runtime_mode.worker on despite APP_RUNTIME_MODE=web=1 in .env.local.php" || bad "worker was '$worker', expected 1"
else
    bad "dispatcher container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-101b GPCS serves in prod, process env still wins over .env.local.php"
start -e VARIABLES_ORDER=GPCS -e RAPIRA_TEST_MARKER=from-env-gpcs
if wait_health; then
    code=$(curl -s -o /dev/null -w '%{http_code}' "${BASE}/")
    body=$(curl -s "${BASE}/")
    { [ "$code" = "200" ] && echo "$body" | grep -q 'OK marker=from-env-gpcs'; } \
        && ok "GPCS serves 200 with the docker -e value" || bad "GPCS did not serve cleanly: $code $body"
else
    bad "GPCS container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-102  classic-mode fallback serves identical responses"
start -e RAPIRA_CONFIG=/app/rapira-classic.toml -e RAPIRA_TEST_MARKER=classic-marker
if wait_health; then
    body=$(curl -s "${BASE}/")
    echo "$body" | grep -q 'OK marker=classic-marker' && ok "classic mode serves via parent runner" || bad "classic response wrong: $body"
else
    bad "classic container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-103  throwable after head: worker survives, next request fine"
start -e RAPIRA_TEST_MARKER=m
if wait_health; then
    instance_before=$(curl -s "${BASE}/" | sed -n 's/.*instance=\([0-9a-f]*\).*/\1/p')
    curl -s -o /dev/null "${BASE}/boom-after-head" || true
    sleep 0.3
    after=$(curl -s "${BASE}/")
    instance_after=$(echo "$after" | sed -n 's/.*instance=\([0-9a-f]*\).*/\1/p')
    echo "$after" | grep -q 'OK marker=' && ok "next request after mid-stream throw is 200" || bad "worker did not recover: $after"
    [ -n "$instance_before" ] && [ "$instance_before" = "$instance_after" ] && ok "the worker caught the throw itself: app instance unchanged ($instance_after)" || bad "app instance changed $instance_before -> $instance_after: the throw escaped to the host"
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-104  multipart upload: small ok, over-limit 413"
start
if wait_health; then
    small=$(mktemp); dd if=/dev/zero of="$small" bs=1024 count=300 status=none
    big=$(mktemp);   dd if=/dev/zero of="$big"   bs=1024 count=2048 status=none
    resp=$(curl -s -F "file=@${small}" "${BASE}/upload")
    echo "$resp" | grep -q 'size=307200' && ok "300 KB upload received and moved" || bad "small upload wrong: $resp"
    code=$(curl -s -o /dev/null -w '%{http_code}' -F "file=@${big}" "${BASE}/upload")
    [ "$code" = "413" ] && ok "2 MB over max_file_size_mb=1 -> 413" || bad "over-limit upload returned $code, expected 413"
    rm -f "$small" "$big"
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-105  sessions persist per client; raw JSON body reaches getContent()"
start
if wait_health; then
    jar=$(mktemp)
    curl -s -c "$jar" "${BASE}/session/set/hello" >/dev/null
    got=$(curl -s -b "$jar" "${BASE}/session/get")
    [ "$got" = "marker:hello" ] && ok "session survives across requests for one client" || bad "session get was '$got'"
    anon=$(curl -s "${BASE}/session/get")
    [ "$anon" = "marker:anonymous" ] && ok "fresh client has no session" || bad "anon client saw '$anon'"
    echoed=$(curl -s -H 'content-type: application/json' -d '{"name":"Rick"}' "${BASE}/echo-json")
    [ "$echoed" = '{"name":"Rick"}' ] && ok "raw JSON body reaches getContent()" || bad "echo-json was '$echoed'"
    rm -f "$jar"
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-108  sessions never leak between clients on one worker"
start
if wait_health; then
    jar_a=$(mktemp)
    jar_b=$(mktemp)
    anon_headers=$(mktemp)

    anonymous_sees_nothing() {
        anon=$(curl -s -D "$anon_headers" "${BASE}/session/get")
        leaked_cookie=$(grep -i '^set-cookie:' "$anon_headers" | grep -e "$id_a" -e "$id_b")
        [ "$anon" = "marker:anonymous" ] && [ -z "$leaked_cookie" ] && ok "$1" || bad "$1: body '$anon', cookie '$leaked_cookie'"
    }

    curl -s -c "$jar_a" "${BASE}/session/set/alpha" >/dev/null
    curl -s -c "$jar_b" "${BASE}/session/set/beta" >/dev/null
    id_a=$(awk '$6 == "PHPSESSID" { print $7 }' "$jar_a")
    id_b=$(awk '$6 == "PHPSESSID" { print $7 }' "$jar_b")
    [ -n "$id_a" ] && [ -n "$id_b" ] && [ "$id_a" != "$id_b" ] && ok "each client gets its own session id" || bad "session ids a='$id_a' b='$id_b'"

    got_a=$(curl -s -b "$jar_a" "${BASE}/session/get")
    got_b=$(curl -s -b "$jar_b" "${BASE}/session/get")
    [ "$got_a" = "marker:alpha" ] && [ "$got_b" = "marker:beta" ] && ok "interleaved clients read only their own session" || bad "a read '$got_a', b read '$got_b'"

    curl -s -b "$jar_a" "${BASE}/session/get" >/dev/null
    anonymous_sees_nothing "anonymous request right after a session request sees no session"

    forged=$(curl -s -b "PHPSESSID=forgedsessionid00000000000000" "${BASE}/session/get")
    [ "$forged" = "marker:anonymous" ] && ok "unknown session id sees no data" || bad "forged id read '$forged'"

    curl -s -b "$jar_a" "${BASE}/session/echo-set/alpha2" >/dev/null
    anonymous_sees_nothing "anonymous request after stray echo output sees no session"

    curl -s -b "$jar_a" "${BASE}/session/stream-boom" >/dev/null
    anonymous_sees_nothing "anonymous request after a crashed session request sees no session"

    got_a=$(curl -s -b "$jar_a" "${BASE}/session/get")
    [ "$got_a" = "marker:alpha2" ] && ok "client session still works after the crash" || bad "a read '$got_a' after the crash"

    rm -f "$jar_a" "$jar_b" "$anon_headers"
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-106  StreamedResponse streams progressively"
start
if wait_health; then
    stream_result=$(python3 - "$PORT" <<'PY'
import socket, sys, time
port = int(sys.argv[1])
s = socket.create_connection(("127.0.0.1", port), timeout=10)
s.sendall(b"GET /stream HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
start = time.time(); first=None; marks=[]
while True:
    try: data = s.recv(4096)
    except socket.timeout: break
    if not data: break
    t = time.time() - start
    if first is None: first = t
    if b"chunk-" in data: marks.append(round(t, 3))
s.close()
ttfb_ok = first is not None and first < 0.5
spread_ok = len(marks) >= 2 and (marks[-1] - marks[0]) >= 0.4
print(("OKSTREAM" if (ttfb_ok and spread_ok) else "BADSTREAM") + " first=%.3f marks=%s" % (first if first is not None else -1, marks))
PY
)
    echo "$stream_result" | grep -q OKSTREAM && ok "chunks arrive progressively ($stream_result)" || bad "not progressive ($stream_result)"
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-107  graceful drain: in-flight request completes on docker stop"
start
if wait_health; then
    tmp=$(mktemp)
    ( curl -s -m 30 "${BASE}/slow" > "$tmp" 2>&1; echo "DONE:$?" >> "$tmp" ) &
    slow_pid=$!
    sleep 1
    t0=$(date +%s)
    docker stop -t 20 "$CID" >/dev/null 2>&1
    t1=$(date +%s)
    wait "$slow_pid" 2>/dev/null || true
    body=$(cat "$tmp")
    echo "$body" | grep -q 'slow-done' && ok "in-flight request completed during drain" || bad "slow request lost during drain: $body"
    [ $((t1 - t0)) -lt 15 ] && ok "drain returned in $((t1 - t0))s (before the 20s deadline)" || bad "drain took $((t1 - t0))s"
    rm -f "$tmp"; docker rm -f "$CID" >/dev/null 2>&1; CID=""
else
    bad "container never became healthy"
fi

# ---------------------------------------------------------------------------
log "IT-110  four worker threads serve in parallel, sessions stay per client"
start -e RAPIRA_CONFIG=/app/rapira-workers.toml
if wait_health; then
    out_dir=$(mktemp -d)
    t0=$(date +%s)
    for i in 1 2 3 4; do curl -s -m 30 "${BASE}/slow" > "${out_dir}/slow-$i" & done
    wait
    t1=$(date +%s)
    done_count=$(grep -l 'slow-done' "$out_dir"/slow-* | wc -l)
    distinct_instances=$(grep -ho 'instance=[0-9a-f]*' "$out_dir"/slow-* | sort -u | wc -l)
    { [ "$done_count" = "4" ] && [ "$distinct_instances" = "4" ] && [ $((t1 - t0)) -lt 8 ]; } \
        && ok "4 concurrent 4s requests on 4 app instances took $((t1 - t0))s" \
        || bad "slow requests: done=$done_count instances=$distinct_instances took $((t1 - t0))s"

    for i in 1 2 3 4 5 6 7 8; do
        ( curl -s -c "${out_dir}/jar-$i" "${BASE}/session/set/client$i" >/dev/null
          curl -s -b "${out_dir}/jar-$i" "${BASE}/session/get" > "${out_dir}/session-$i" ) &
    done
    wait
    mismatched=""
    for i in 1 2 3 4 5 6 7 8; do
        [ "$(cat "${out_dir}/session-$i")" = "marker:client$i" ] || mismatched="${mismatched} $i"
    done
    [ -z "$mismatched" ] && ok "8 concurrent clients each read only their own session" || bad "clients with a wrong session:${mismatched}"
    rm -rf "${out_dir:?}"
else
    bad "multi-worker container never became healthy"
    docker logs "$CID" 2>&1 | tail -20
fi

# ---------------------------------------------------------------------------
# IT-109: one long-lived database connection per worker, replaced when the server drops it.
DB_NET="rapira-it-db"
DB_CID=""
DB_KIND=""

db_cleanup() {
    [ -n "$DB_CID" ] && docker rm -f "$DB_CID" >/dev/null 2>&1
    DB_CID=""
    docker network rm "$DB_NET" >/dev/null 2>&1 || true
}
trap 'cleanup; db_cleanup' EXIT

db_sql() {
    if [ "$DB_KIND" = "pgsql" ]; then
        docker exec "$DB_CID" psql -U app -d app -tAc "$1" 2>/dev/null
    else
        docker exec "$DB_CID" mariadb -uroot -proot -N -e "$1" 2>/dev/null
    fi
}

start_db() {
    DB_KIND="$1"
    db_cleanup
    docker network create "$DB_NET" >/dev/null
    if [ "$DB_KIND" = "pgsql" ]; then
        DB_CID=$(docker run -d --network "$DB_NET" --network-alias db \
            -e POSTGRES_USER=app -e POSTGRES_PASSWORD=app -e POSTGRES_DB=app postgres:17-alpine@sha256:266d3c257594e195b309ae9d1805e54c788f1d7b375f56bf6c367aac6c917e7b)
    else
        DB_CID=$(docker run -d --network "$DB_NET" --network-alias db \
            -e MARIADB_ROOT_PASSWORD=root -e MARIADB_USER=app -e MARIADB_PASSWORD=app -e MARIADB_DATABASE=app mariadb:11@sha256:c4124d1afa875e47f2892edf26b482fa54f796e2f342d3717a04ca091a22a9bd)
    fi
    # The images restart the server once after init; wait for a query to succeed twice in a row.
    for _ in $(seq 1 90); do
        db_sql "SELECT 1" >/dev/null && sleep 1 && db_sql "SELECT 1" >/dev/null && break
        sleep 1
    done
    if [ "$DB_KIND" = "pgsql" ]; then
        db_sql "CREATE DATABASE sessions" >/dev/null
        docker exec "$DB_CID" psql -U app -d sessions -tAc "CREATE TABLE sessions (sess_id VARCHAR(128) NOT NULL PRIMARY KEY, sess_data BYTEA NOT NULL, sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL)" >/dev/null
    else
        db_sql "CREATE DATABASE sessions; GRANT ALL ON sessions.* TO 'app'@'%'; CREATE TABLE sessions.sessions (sess_id VARBINARY(128) NOT NULL PRIMARY KEY, sess_data LONGBLOB NOT NULL, sess_lifetime INTEGER UNSIGNED NOT NULL, sess_time INTEGER UNSIGNED NOT NULL) COLLATE utf8mb4_bin, ENGINE = InnoDB" >/dev/null
    fi
}

session_backends() {
    if [ "$DB_KIND" = "pgsql" ]; then
        db_sql "SELECT pid FROM pg_stat_activity WHERE datname = 'sessions' ORDER BY pid" | tr '\n' ' '
    else
        db_sql "SELECT ID FROM information_schema.PROCESSLIST WHERE DB = 'sessions' ORDER BY ID" | tr '\n' ' '
    fi
}

kill_backend() {
    if [ "$DB_KIND" = "pgsql" ]; then
        db_sql "SELECT pg_terminate_backend($1)" >/dev/null
    else
        db_sql "KILL $1" >/dev/null
    fi
}

kill_session_backends() {
    for backend in $(session_backends); do kill_backend "$backend"; done
    sleep 0.5
}

db_backend() { curl -s "${BASE}/db/backend" | sed -n 's/^backend:\([0-9]*\)$/\1/p'; }

session_id() { awk '$6 == "PHPSESSID" { print $7 }' "$1"; }

held_advisory_locks() {
    if [ "$DB_KIND" = "pgsql" ]; then
        db_sql "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND granted"
    else
        db_sql "SELECT COUNT(IS_USED_LOCK('$1'))"
    fi
}

rename_sessions_table() {
    if [ "$DB_KIND" = "pgsql" ]; then
        docker exec "$DB_CID" psql -U app -d sessions -tAc "ALTER TABLE $1 RENAME TO $2" >/dev/null
    else
        db_sql "RENAME TABLE sessions.$1 TO sessions.$2" >/dev/null
    fi
}

advisory_lock_suite() {
    local jar="$1" tmp="$2" sid
    sid=$(session_id "$jar")

    ( curl -s -b "$jar" "${BASE}/session/slow-set/gamma" > "$tmp" ) &
    slow_pid=$!
    sleep 1
    during=$(held_advisory_locks "$sid")
    wait "$slow_pid" 2>/dev/null || true
    after=$(held_advisory_locks "$sid")
    [ "$during" = "1" ] && [ "$after" = "0" ] && ok "advisory lock held during the request, released after it" || bad "advisory locks during=$during after=$after"

    ( curl -s -b "$jar" -w '\n%{http_code}' "${BASE}/session/slow-set/delta" > "$tmp" ) &
    slow_pid=$!
    sleep 1
    rename_sessions_table sessions sessions_off
    wait "$slow_pid" 2>/dev/null || true
    rename_sessions_table sessions_off sessions
    failed_code=$(tail -1 "$tmp")
    leftover=$(held_advisory_locks "$sid")
    [ "$failed_code" = "500" ] && [ "$leftover" = "0" ] && ok "failed session write on a live connection leaves no advisory lock behind" || bad "after failed write: code=$failed_code leftover locks=$leftover"

    rename_sessions_table sessions sessions_off
    failed_code=$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" "${BASE}/session/get")
    leftover=$(held_advisory_locks "$sid")
    rename_sessions_table sessions_off sessions
    [ "$failed_code" = "500" ] && [ "$leftover" = "0" ] && ok "failed session read on a live connection leaves no advisory lock behind" || bad "after failed read: code=$failed_code leftover locks=$leftover"

    got=$(curl -s -m 5 -b "$jar" "${BASE}/session/get")
    [ "$got" = "marker:gamma" ] && ok "session usable after the failed read and write" || bad "after failed read and write read '$got'"
}

db_suite() {
    local kind="$1" app_env="$2" database_url="$3" session_dsn="$4"
    log "IT-109  ${kind} (${app_env}): one long-lived Doctrine and session connection, replaced when the server drops it"
    start_db "$kind"
    start --network "$DB_NET" -e APP_ENV="$app_env" -e DATABASE_URL="$database_url" -e SESSION_DSN="$session_dsn"
    if ! wait_health; then
        bad "container never became healthy"
        docker logs "$CID" 2>&1 | tail -20
        return
    fi

    b1=$(db_backend); b2=$(db_backend); b3=$(db_backend)
    [ -n "$b1" ] && [ "$b1" = "$b2" ] && [ "$b2" = "$b3" ] && ok "Doctrine keeps one connection across requests ($b1)" || bad "Doctrine backends '$b1' '$b2' '$b3'"

    kill_backend "$b3"; sleep 0.5
    resp=$(curl -s -w '\n%{http_code}' "${BASE}/db/backend")
    code=$(printf '%s' "$resp" | tail -1)
    b4=$(printf '%s' "$resp" | head -1 | sed -n 's/^backend:\([0-9]*\)$/\1/p')
    [ "$code" = "200" ] && [ -n "$b4" ] && [ "$b4" != "$b3" ] && ok "killed Doctrine connection replaced before the request ($b3 -> $b4)" || bad "after kill: code=$code backend='$b4' resp='$resp'"

    jar=$(mktemp)
    curl -s -c "$jar" "${BASE}/session/set/alpha" >/dev/null
    s1=$(session_backends)
    curl -s -b "$jar" "${BASE}/session/get" >/dev/null
    curl -s -b "$jar" "${BASE}/session/get" >/dev/null
    s2=$(session_backends)
    [ "$(echo "$s1" | wc -w)" = "1" ] && [ "$s1" = "$s2" ] && ok "session keeps one connection across requests ($s1)" || bad "session backends '$s1' then '$s2'"

    kill_session_backends
    got=$(curl -s -b "$jar" "${BASE}/session/get")
    [ "$got" = "marker:alpha" ] && ok "session read survives a killed connection" || bad "after kill read '$got'"

    tmp=$(mktemp)
    ( curl -s -b "$jar" -w '\n%{http_code}' "${BASE}/session/slow-set/beta" > "$tmp" ) &
    slow_pid=$!
    sleep 1
    kill_session_backends
    wait "$slow_pid" 2>/dev/null || true
    slow_code=$(tail -1 "$tmp")
    got=$(curl -s -b "$jar" "${BASE}/session/get")
    [ "$slow_code" = "200" ] && [ "$got" = "marker:beta" ] && ok "session write survives a connection killed mid-request" || bad "mid-request kill: code=$slow_code then read '$got'"

    s3=$(session_backends)
    [ "$(echo "$s3" | wc -w)" = "1" ] && ok "still one session connection after reconnects ($s3)" || bad "session backends after reconnects '$s3'"

    if [ "$app_env" = "db_advisory" ]; then
        advisory_lock_suite "$jar" "$tmp"
    fi

    if [ "$FAIL" != "0" ]; then docker logs "$CID" 2>&1 | tail -20; fi
    rm -f "$jar" "$tmp"
    cleanup
    db_cleanup
}

PG_DATABASE_URL="postgresql://app:app@db:5432/app?serverVersion=17&charset=utf8"
PG_SESSION_DSN="postgresql://app:app@db:5432/sessions"
MARIA_DATABASE_URL="mysql://app:app@db:3306/app?serverVersion=11.8.2-MariaDB&charset=utf8mb4"
MARIA_SESSION_DSN="mysql://app:app@db:3306/sessions"

db_suite pgsql db "$PG_DATABASE_URL" "$PG_SESSION_DSN"
db_suite mariadb db "$MARIA_DATABASE_URL" "$MARIA_SESSION_DSN"
db_suite pgsql db_advisory "$PG_DATABASE_URL" "$PG_SESSION_DSN"
db_suite mariadb db_advisory "$MARIA_DATABASE_URL" "$MARIA_SESSION_DSN"

# ---------------------------------------------------------------------------
# IT-111: the gRPC pool. grpcurl joins the Rapira container's network namespace and reads the
# schema through reflection, so it needs no proto files.
GRPCURL_IMAGE="fullstorydev/grpcurl:v1.9.3@sha256:085e183ca334eb4e81ca81ee12cbb2b2737505d1d77f5e33dabc5d066593d998"

grpcurl_run() { docker run --rm --network "container:${CID}" "$GRPCURL_IMAGE" -plaintext "$@" 2>&1; }
grpc_call()   { grpcurl_run -d "$2" 127.0.0.1:8000 "echo.v1.EchoService/$1"; }
reply_texts() { printf '%s\n' "$1" | sed -n 's/^  "text": "\([^"]*\)",*$/\1/p' | paste -sd ' ' -; }
reply_instances() { printf '%s\n' "$1" | sed -n 's/^  "instance": "\([0-9a-f]*\)"$/\1/p' | paste -sd ' ' -; }
status_code() { printf '%s\n' "$1" | sed -n 's/^  Code: //p'; }

wait_grpc() {
    for _ in $(seq 1 40); do
        grpcurl_run 127.0.0.1:8000 list | grep -q '^echo.v1.EchoService$' && return 0
        sleep 0.25
    done
    return 1
}

log "IT-111  gRPC pool: unary, server streaming, error statuses, one worker across calls"
start -e RAPIRA_CONFIG=/app/rapira-grpc.toml
if wait_grpc; then
    resp=$(grpc_call Echo '{"text":"hello"}')
    [ "$(reply_texts "$resp")" = "hello" ] && [ -z "$(status_code "$resp")" ] && ok "unary Echo returns the text" || bad "Echo answered: $resp"

    grep -q 'rapira grpc worker started' <(docker logs "$CID" 2>&1) && ok "logged grpc worker start" || bad "no grpc worker-start log line"

    resp=$(grpc_call Count '{"count":5}')
    [ "$(reply_texts "$resp")" = "1 2 3 4 5" ] && [ -z "$(status_code "$resp")" ] && ok "Count 5 arrives as 5 messages, then OK" || bad "Count answered: $resp"

    resp=$(grpc_call Fail '{"text":"x"}')
    [ "$(status_code "$resp")" = "NotFound" ] && ok "GrpcException(NotFound) arrives as NotFound" || bad "Fail answered: $resp"

    resp=$(grpc_call Crash '{"text":"x"}')
    after=$(grpc_call Echo '{"text":"after-crash"}')
    instance_after=$(reply_instances "$after")
    worker_starts=$(docker logs "$CID" 2>&1 | grep -c 'rapira grpc worker started' || true)
    [ "$(status_code "$resp")" = "Internal" ] && ok "crashing handler arrives as Internal" || bad "Crash answered: $resp"
    [ "$(reply_texts "$after")" = "after-crash" ] && ok "the call after the crash succeeds" || bad "after the crash: $after"
    [ "$worker_starts" = "1" ] && ok "the worker caught the crash itself: one worker start across the crash" || bad "the worker script started ${worker_starts} times: the crash escaped to the host"

    resp=$(grpc_call CountThenFail '{"text":"x"}')
    [ "$(reply_texts "$resp")" = "1 2" ] && [ "$(status_code "$resp")" = "Aborted" ] && ok "CountThenFail arrives as 2 messages, then Aborted" || bad "CountThenFail answered: $resp"

    resp=$(grpc_call Shout '{"text":"x"}')
    [ "$(status_code "$resp")" = "Unimplemented" ] && ok "RPC without a PHP handler arrives as Unimplemented" || bad "Shout answered: $resp"

    # Tripwire, not coverage: Rapira 0.11.0 answers request streams itself, before PHP runs.
    # When this fails, Rapira serves them: assert Collect's real reply instead.
    resp=$(grpc_call Collect '{"text":"a"} {"text":"b"}')
    { [ "$(status_code "$resp")" = "Unimplemented" ] && printf '%s' "$resp" | grep -q 'method not found: echo.v1.EchoService/Collect'; } \
        && ok "Rapira 0.11.0 answers the client-streaming Collect with Unimplemented" \
        || bad "Collect answered (Rapira may serve request streams now): $resp"

    succeeded=0; instances="${instance_after} "
    for i in $(seq 1 50); do
        resp=$(grpc_call Echo "{\"text\":\"call-${i}\"}")
        [ "$(reply_texts "$resp")" = "call-${i}" ] && succeeded=$((succeeded + 1))
        instances="${instances}$(reply_instances "$resp") "
    done
    [ "$succeeded" = "50" ] && ok "50 sequential unary calls all succeed" || bad "only $succeeded of 50 unary calls succeeded"
    distinct_instances=$(echo "$instances" | tr ' ' '\n' | sort -u | grep -c '[0-9a-f]' || true)
    [ "$distinct_instances" = "1" ] && ok "served by one app instance" || bad "expected 1 app instance, saw $distinct_instances"
else
    bad "grpc container never answered reflection"
    docker logs "$CID" 2>&1 | tail -20
fi
cleanup

# ---------------------------------------------------------------------------
log "IT-112  debug: every request and call runs the code on disk, a broken container is reported and recovers"
# Symfony compares file times by the second: an edit in the second of the last container build goes unseen.
edit_app() { sleep 1.1; docker exec "$CID" sed -i "$2" "/app/$1"; }
start -e APP_ENV=dev -e APP_DEBUG=1 -e RAPIRA_TEST_MARKER=dev -e RAPIRA_CONFIG=/app/rapira-workers.toml
if wait_health; then
    instances=""
    for _ in 1 2 3 4 5 6; do instances="${instances}$(curl -s "${BASE}/" | sed -n 's/.*instance=\([0-9a-f]*\).*/\1/p') "; done
    distinct_instances=$(echo "$instances" | tr ' ' '\n' | sort -u | grep -c '[0-9a-f]' || true)
    [ "$distinct_instances" = "6" ] && ok "6 requests, 6 app instances" || bad "expected 6 app instances, saw $distinct_instances"

    edit_app src/Controller/HomeController.php "s/'OK marker='/'EDITED marker='/"
    edited=0
    for _ in 1 2 3 4 5 6 7 8; do curl -s "${BASE}/" | grep -q '^EDITED' && edited=$((edited + 1)); done
    [ "$edited" = "8" ] && ok "a changed controller answers all 8 next requests" || bad "only $edited of 8 requests ran the changed controller"

    edit_app config/services.php 's/->autoconfigure();/->autoconfigure()->broken();/'
    resp=$(curl -s -w '\n%{http_code}' "${BASE}/")
    [ "$(printf '%s' "$resp" | tail -1)" = "500" ] && printf '%s' "$resp" | grep -q 'broken' && ok "a broken container answers 500 and names the error" || bad "broken container answered: $(printf '%s' "$resp" | tail -c 200)"
    edit_app config/services.php 's/->broken()//'
    curl -s "${BASE}/" | grep -q '^EDITED' && ok "the next request works once the container is fixed" || bad "no recovery after the fix"
else
    bad "debug container never became healthy"
    docker logs "$CID" 2>&1 | tail -20
fi

start -e APP_ENV=dev -e APP_DEBUG=1 -e RAPIRA_CONFIG=/app/rapira-grpc.toml
if wait_grpc; then
    grpc_call Echo '{"text":"before"}' >/dev/null
    edit_app src/Grpc/EchoService.php 's/reply(\$request->getText())/reply("edited " . $request->getText())/'
    first=$(reply_texts "$(grpc_call Echo '{"text":"one"}')")
    second=$(reply_texts "$(grpc_call Echo '{"text":"two"}')")
    [ "$first" = "edited one" ] && [ "$second" = "edited two" ] && ok "a changed gRPC service answers the next calls" || bad "after the edit: '$first' '$second'"

    resp=$(grpc_call Count '{"count":3}')
    [ "$(reply_texts "$resp")" = "1 2 3" ] && ok "a stream still arrives whole" || bad "Count answered: $resp"

    edit_app config/services.php 's/->autoconfigure();/->autoconfigure()->broken();/'
    resp=$(grpc_call Echo '{"text":"x"}')
    [ "$(status_code "$resp")" = "Internal" ] && printf '%s' "$resp" | grep -q 'broken' && ok "a broken container arrives as Internal and names the error" || bad "broken container answered: $resp"
else
    bad "debug grpc container never answered reflection"
    docker logs "$CID" 2>&1 | tail -20
fi
cleanup

# ---------------------------------------------------------------------------
log "Integration summary: ${PASS} passed, ${FAIL} failed"
[ "$FAIL" = "0" ]
