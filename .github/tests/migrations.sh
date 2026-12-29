#!/usr/bin/env bash
# Runs the image against MySQL 9 (production) and MariaDB 11.4 (development).
#
# On both engines an empty database and a database of the first version must end with the same schema, no lookup may
# be lost, a second start must change nothing, a broken migration must stop the start, and the site must answer.
# Usage: .github/tests/migrations.sh   (needs only Docker)
set -euo pipefail
cd "$(dirname "$0")/../.."

readonly RUN="hw-test-$$"
readonly IMAGE="$RUN"
broken=$(mktemp -d)

cleanup() {
    # -v also removes the data volumes that the database images create.
    docker rm -fv "$RUN-mysql" "$RUN-mariadb" "$RUN-site" >/dev/null 2>&1 || true
    docker network rm "$RUN" >/dev/null 2>&1 || true
    docker rmi "$IMAGE" >/dev/null 2>&1 || true
    rm -rf "$broken"
}
trap cleanup EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

# sql ENGINE [client arguments]: the MariaDB client is "mariadb", the MySQL client is "mysql".
sql() {
    local engine=$1
    shift
    docker exec -i -e MYSQL_PWD=root "$RUN-$engine" "$engine" -h127.0.0.1 -uroot -N "$@"
}

start_database() {
    docker run -d --name "$RUN-$1" --network "$RUN" -e MYSQL_ROOT_PASSWORD=root "$2" >/dev/null
}

wait_for_database() {
    for _ in $(seq 90); do
        if sql "$1" -e 'SELECT 1' >/dev/null 2>&1; then
            return
        fi
        sleep 1
    done
    fail "$1 did not start"
}

# app ENGINE DATABASE [docker run arguments]
# The two engines get the two sets of setting names: hosting platforms use MYSQL_*, the Compose file uses DB_*.
app() {
    local engine=$1 database=$2 settings
    shift 2
    if [ "$engine" = mysql ]; then
        settings=(-e "MYSQL_HOST=$RUN-mysql" -e MYSQL_PORT=3306 -e MYSQL_USER=root -e MYSQL_PASSWORD=root -e "MYSQL_DATABASE=$database")
    else
        settings=(-e "DB_HOST=$RUN-mariadb" -e DB_USER=root -e DB_PASS=root -e "DB_NAME=$database")
    fi
    docker run --network "$RUN" "${settings[@]}" -e SITE_URL=http://localhost:8080 -e DEBUG=false "$@"
}

# DomainStatusTimestamp is a column of old databases that nothing uses; an upgrade does not delete it.
schema() {
    sql "$1" -e "
        SELECT table_name, column_name, column_type, is_nullable, extra, generation_expression, collation_name
          FROM information_schema.columns
          WHERE table_schema = '$2' AND column_name <> 'DomainStatusTimestamp' ORDER BY 1, 2;
        SELECT table_name, index_name, seq_in_index, column_name, sub_part, non_unique
          FROM information_schema.statistics WHERE table_schema = '$2' ORDER BY 1, 2, 3;
        SELECT table_name, partition_name, partition_description
          FROM information_schema.partitions WHERE table_schema = '$2' AND partition_name IS NOT NULL ORDER BY 1, 2;"
}

expect() {
    [ "$2" = "$3" ] || fail "$1: expected '$3', got '$2'"
}

check_migrations() {
    local engine=$1 output long code
    long=$(printf 'a%.0s' {1..271})

    sql "$engine" -e 'CREATE DATABASE empty_start; CREATE DATABASE first_version; CREATE DATABASE broken'
    sql "$engine" first_version < .github/tests/first-schema.sql
    sql "$engine" first_version -e "
        INSERT INTO whois_log (domain, ip) VALUES ('example.com', '192.0.2.7'), ('$long', '192.0.2.8');
        INSERT INTO ssl_log (domain, ip) VALUES ('example.com', '2001:db8::1');
        INSERT INTO whois_response (domain, whois) VALUES ('example.com', 'raw record')"

    app "$engine" empty_start --rm "$IMAGE" php migrate.php
    app "$engine" first_version --rm "$IMAGE" php migrate.php
    diff <(schema "$engine" empty_start) <(schema "$engine" first_version) || fail "$engine: the two schemas differ"
    expect "$engine: number of tables" "$(sql "$engine" -e "SELECT COUNT(*) >= 11 FROM information_schema.tables WHERE table_schema = 'empty_start'")" 1

    expect "$engine: kept lookups" "$(sql "$engine" first_version -e 'SELECT (SELECT COUNT(*) FROM whois_log) + (SELECT COUNT(*) FROM ssl_log)')" 3
    expect "$engine: kept record" "$(sql "$engine" first_version -e 'SELECT whois FROM whois_response')" 'raw record'
    expect "$engine: counted lookups" "$(sql "$engine" first_version -e "SELECT requests FROM lookup_domains WHERE domain = 'example.com'")" 2
    expect "$engine: counted hours" "$(sql "$engine" first_version -e 'SELECT SUM(requests) FROM lookup_hours')" 3

    output=$(app "$engine" first_version --rm "$IMAGE" php migrate.php)
    expect "$engine: second run" "$output" 'The database schema is current.'

    # A statement that fails must stop the start of the container, or new code would run on an old schema.
    # Exit code 124 means that Apache started and ran until the time limit.
    code=0
    output=$(app "$engine" broken --rm -v "$broken:/var/www/html/migrations:ro" "$IMAGE" timeout 10 sh -c "$start" 2>&1) || code=$?
    expect "$engine: exit code of a failed migration" "$code" 1
    [[ $output == *'Migration failed: '*a_table_that_does_not_exist* ]] || fail "$engine: unexpected end of a failed migration: $output"

    echo "ok: migrations on $engine"
}

status() {
    docker exec "$RUN-site" curl -s -o /dev/null -w '%{http_code}' "http://localhost:8080$1"
}

check_site() {
    local engine=$1 path
    app "$engine" empty_start -d --name "$RUN-site" "$IMAGE" >/dev/null
    for _ in $(seq 30); do
        if [ "$(status /health.php)" = 200 ]; then
            break
        fi
        sleep 1
    done
    for path in /health.php / /en /ssl /whois/example.com /mcp-kurulumu /en/mcp-setup /gizlilik /admin.php /robots.txt /sitemap.xml /share/home.png /en/share/ssl/example.com.png /css/retro.css /js/app.js; do
        expect "$engine: $path" "$(status "$path")" 200
    done
    for path in /migrate.php /migrations/001_first_tables.sql /Dockerfile /.htaccess; do
        expect "$engine: $path" "$(status "$path")" 403
    done
    docker rm -f "$RUN-site" >/dev/null
    echo "ok: site on $engine"
}

echo 'SELECT * FROM a_table_that_does_not_exist;' > "$broken/001_broken.sql"
chmod 755 "$broken"

docker build -q -t "$IMAGE" . >/dev/null
# The start command of the image. The test of a failed migration adds a time limit to it.
start=$(docker inspect -f '{{index .Config.Cmd 2}}' "$IMAGE")
docker network create "$RUN" >/dev/null
start_database mysql mysql:9
start_database mariadb mariadb:11.4

for engine in mysql mariadb; do
    wait_for_database "$engine"
    check_migrations "$engine"
    check_site "$engine"
done
