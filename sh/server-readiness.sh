#!/usr/bin/env bash
# MCity: בדיקת מוכנות שרת. קריאה בלבד: לא כותבת, לא מתקינה ולא משנה דבר.
# הדפסה: [PASS] [FAIL] [WARN] [INFO]. קוד יציאה 1 אם יש FAIL.
#
# שני מצבים:
#   server   רץ על השרת (SSH כ-root או כמשתמש האתר). בדיקות PHP, הרחבות, wp, דיסק, cron, Redis, ולכל התקנת וורדפרס: מסד, איסוף, cron, תוספים.
#            מהמחשב שלך, בלי להעתיק קובץ לשרת:   ssh root@109.237.76.48 'bash -s -- server' < tools/server-readiness.sh
#   remote   רץ מהמחשב שלך (דורש dig, curl, openssl; ב-WSL: sudo apt install dnsutils). בדיקות DNS, TTL, מייל ו-SSL.
#            bash tools/server-readiness.sh remote            (לפני המעבר)
#            PHASE=post bash tools/server-readiness.sh remote (אחרי החלפת ה-DNS)
#
# משתני סביבה (אופציונלי): SITE_USER, SERVER_IP, DOMAIN, SOCKET, WP_BIN, PHASE=pre|post, HOSTS
# אין בקובץ סיסמאות. הוא לא מדפיס פרטי חיבור למסד.

main() {
	LC_ALL=C; export LC_ALL
	MODE="${1:-}"
	SITE_USER="${SITE_USER:-mcity}"
	SERVER_IP="${SERVER_IP:-109.237.76.48}"
	DOMAIN="${DOMAIN:-mcity.co.il}"
	HOSTS="${HOSTS:-www.mcity.co.il cards.mcity.co.il hamumhim.mcity.co.il}"
	SOCKET="${SOCKET:-/home/mcity/.redis/redis.sock}"
	WP_BIN="${WP_BIN:-/usr/local/bin/wp}"
	PHASE="${PHASE:-pre}"
	DOMAINS_DIR="${DOMAINS_DIR:-/home/$SITE_USER/domains}"
	WANT_COLLATION="${WANT_COLLATION:-utf8mb4_unicode_520_ci}"
	PASS=0; FAIL=0; WARN=0

	ok()   { printf '[PASS] %s\n' "$*"; PASS=$((PASS + 1)); }
	bad()  { printf '[FAIL] %s\n' "$*"; FAIL=$((FAIL + 1)); }
	warn() { printf '[WARN] %s\n' "$*"; WARN=$((WARN + 1)); }
	info() { printf '[INFO] %s\n' "$*"; }
	sec()  { printf '\n== %s\n' "$*"; }
	ge()   { [ "${1:-0}" -ge "$2" ] 2>/dev/null; }

	case "$MODE" in
		server) server_checks ;;
		remote) remote_checks ;;
		*) echo "usage: $0 server|remote   (see the header of this file)"; return 2 ;;
	esac
	printf '\n== summary: %d pass, %d warn, %d fail\n' "$PASS" "$WARN" "$FAIL"
	[ "$FAIL" -eq 0 ]
}

# מריץ סקריפט שמגיע ב-stdin כמשתמש האתר (מ-root דרך sudo, אחרת ישירות). READINESS_SELF=1 רק לבדיקות של הסקריפט עצמו.
as_user() {
	if [ "$(id -u)" = 0 ] && [ -z "${READINESS_SELF:-}" ]; then
		sudo -u "$SITE_USER" -i -- bash -s
	else
		bash -s
	fi
}

kv() { printf '%s\n' "$OUT" | sed -n "s/^$1=//p" | head -1; }

server_checks() {
	if [ "$(id -u)" = 0 ] && [ -z "${READINESS_SELF:-}" ]; then
		info "running as root; user checks run as '$SITE_USER' through sudo"
		command -v sudo >/dev/null 2>&1 || { bad "sudo is missing, run this as $SITE_USER"; return; }
	fi

	sec "PHP (CLI, as the site user)"
	OUT=$( { printf 'SOCK=%q; export SOCK\n' "$SOCKET"; cat <<'EOS'
echo "user=$(whoami)"
php <<'PHP'
<?php
function b($v){ $v=trim((string)$v); if($v==='-1') return PHP_INT_MAX; $n=(int)$v; switch(strtolower(substr($v,-1))){case 'g':$n*=1024; case 'm':$n*=1024; case 'k':$n*=1024;} return $n; }
echo "php_v=", PHP_VERSION, "\n";
echo "mem_mb=", intdiv(b(ini_get('memory_limit')), 1048576), "\n";
echo "upload_mb=", intdiv(min(b(ini_get('upload_max_filesize')), b(ini_get('post_max_size'))), 1048576), "\n";
echo "input_vars=", ini_get('max_input_vars'), "\n";
echo "opcache=", ini_get('opcache.enable'), "\n";
echo "charset=", ini_get('default_charset'), "\n";
echo "webp=", function_exists('imagewebp') ? 1 : 0, "\n";
foreach (array('mysqli','mysqlnd','curl','openssl','mbstring','intl','xml','dom','simplexml','zip','fileinfo','exif','iconv','json','sodium','gd','imagick','redis') as $e) { echo "ext_$e=", extension_loaded($e) ? 1 : 0, "\n"; }
$s = @stream_socket_client('unix://' . getenv('SOCK'), $en, $em, 3);
if ($s) { fwrite($s, "PING\r\n"); echo "redis_ping=", trim((string)fgets($s)), "\n"; } else { echo "redis_ping=ERR $em\n"; }
PHP
echo "crontab_lines=$(crontab -l 2>/dev/null | grep -vcE '^\s*(#|$|MAILTO|PATH|SHELL)')"
EOS
	} | as_user 2>&1 )
	v=$(kv php_v)
	case "$v" in
		8.3.*) ok "PHP $v" ;;
		8.[4-9].*) warn "PHP $v (agreed version is 8.3, confirm with the designer)" ;;
		"") bad "PHP did not run as $SITE_USER: $(printf '%s' "$OUT" | head -2 | tr '\n' ' ')" ;;
		*) bad "PHP $v (need 8.3)" ;;
	esac
	mm=$(kv mem_mb); [ "${mm:-0}" -gt 1000000 ] 2>/dev/null && mm="unlimited" || mm="${mm}M"
	ge "$(kv mem_mb)" 512 && ok "memory_limit $mm" || bad "memory_limit $mm (need 512M or more)"
	ge "$(kv upload_mb)" 128 && ok "upload/post limit $(kv upload_mb)M" || bad "upload/post limit $(kv upload_mb)M (need 128M)"
	ge "$(kv input_vars)" 5000 && ok "max_input_vars $(kv input_vars)" || warn "max_input_vars $(kv input_vars) in CLI (need 5000; the web value is set in the panel: Select PHP Version > Options, verify it there)"
	[ "$(kv opcache)" = "1" ] && ok "opcache enabled" || warn "opcache.enable=$(kv opcache) in CLI (CLI value can differ from web)"
	[ "$(kv charset)" = "UTF-8" ] && ok "default_charset UTF-8" || bad "default_charset=$(kv charset)"
	[ "$(kv webp)" = "1" ] && ok "GD with WebP" || bad "GD has no WebP support"
	miss=""
	for e in mysqli mysqlnd curl openssl mbstring intl xml dom simplexml zip fileinfo exif iconv json sodium gd; do [ "$(kv ext_$e)" = "1" ] || miss="$miss $e"; done
	[ -z "$miss" ] && ok "required PHP extensions present" || bad "missing PHP extensions:$miss"
	[ "$(kv ext_imagick)" = "1" ] && ok "imagick present" || warn "imagick missing (recommended, not required: GD has WebP)"
	[ "$(kv ext_redis)" = "1" ] && ok "phpredis extension present" || warn "phpredis extension missing (Redis cache works faster with it)"
	[ "$(kv redis_ping)" = "+PONG" ] && ok "Redis answers on $SOCKET" || bad "Redis socket: $(kv redis_ping)"
	c=$(kv crontab_lines)
	info "user crontab has ${c:-?} job line(s)"

	sec "WP-CLI and disk"
	OUT=$( { printf 'WPB=%q\n' "$WP_BIN"; echo 'echo "wp_v=$("$WPB" --version 2>&1 | head -1)"'; } | as_user 2>&1 )
	case "$(kv wp_v)" in
		"WP-CLI "*) ok "$(kv wp_v) ($WP_BIN)" ;;
		*) bad "WP-CLI does not run as $SITE_USER ($(kv wp_v)). Use the full path $WP_BIN or add /usr/local/bin to PATH" ;;
	esac
	avail=$(df -BG --output=avail /home 2>/dev/null </dev/null | tail -1 | tr -dc '0-9')
	used=$(df --output=pcent /home 2>/dev/null </dev/null | tail -1 | tr -dc '0-9')
	ge "$avail" 30 && ok "disk: ${avail}GB free" || bad "disk: only ${avail:-?}GB free (images alone need about 2.5GB, plus backups)"
	[ "${used:-100}" -lt 80 ] && ok "disk usage ${used}%" || warn "disk usage ${used}% (SPD alert threshold is 80%)"

	sec "WordPress installations under $DOMAINS_DIR"
	found=0
	for root in "$DOMAINS_DIR"/*/public_html; do
		[ -d "$root" ] || continue
		name=$(basename "$(dirname "$root")")
		if [ ! -f "$root/wp-config.php" ]; then info "$name: no WordPress installed yet"; continue; fi
		found=$((found + 1))
		OUT=$( { printf 'SITE=%q; WPB=%q; WANT=%q\n' "$root" "$WP_BIN" "$WANT_COLLATION"; cat <<'EOS'
w() { "$WPB" --path="$SITE" --skip-plugins --skip-themes "$@" 2>/dev/null; }
q() { w eval "global \$wpdb; echo \$wpdb->get_var(\"$1\");"; }
echo "core=$(w core version)"
echo "url=$(w option get siteurl)"
echo "db_ver=$(q 'SELECT VERSION()')"
echo "ft_min=$(q 'SELECT @@innodb_ft_min_token_size')"
echo "db_coll=$(q 'SELECT @@collation_database')"
echo "tbl_coll=$(q "SELECT GROUP_CONCAT(DISTINCT table_collation) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'")"
echo "non_innodb=$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND engine<>'InnoDB'")"
echo "cron_off=$(w config get DISABLE_WP_CRON || echo undefined)"
echo "redis_prefix=$(w config get WP_REDIS_PREFIX || echo undefined)"
echo "redis_plugin=$(w plugin is-active redis-cache && echo yes || echo no)"
echo "search_plugin=$(w plugin is-active mcity-search && echo yes || echo no)"
echo "cron_job=$(crontab -l 2>/dev/null | grep -cF "$SITE")"
EOS
		} | as_user 2>&1 )
		sec "site: $name"
		core=$(kv core)
		if [ -z "$core" ]; then bad "$name: wp-config.php exists but WP-CLI cannot read the site (database not reachable or broken install)"; continue; fi
		ok "$name: WordPress $core, $(kv url)"
		case "$(kv db_ver)" in
			*MariaDB*) ok "$name: database $(kv db_ver)" ;;
			*) warn "$name: database version '$(kv db_ver)' (expected MariaDB 10.11 or newer)" ;;
		esac
		[ "$(kv non_innodb)" = "0" ] && ok "$name: all tables InnoDB" || bad "$name: $(kv non_innodb) table(s) are not InnoDB (FULLTEXT search needs InnoDB)"
		case "$(kv tbl_coll)" in
			*,*) bad "$name: tables use mixed collations: $(kv tbl_coll)" ;;
			"") warn "$name: could not read table collations" ;;
			*) [ "$(kv tbl_coll)" = "$WANT_COLLATION" ] && ok "$name: collation $(kv tbl_coll)" || warn "$name: collation is $(kv tbl_coll) (agreed: $WANT_COLLATION)" ;;
		esac
		[ "$(kv db_coll)" = "$WANT_COLLATION" ] || warn "$name: database default collation is $(kv db_coll)"
		case "$(kv ft_min)" in
			2) ok "$name: innodb_ft_min_token_size=2" ;;
			3) warn "$name: innodb_ft_min_token_size=3 (search has a workaround; 2 is better, and changing it needs an index rebuild)" ;;
			*) warn "$name: innodb_ft_min_token_size='$(kv ft_min)'" ;;
		esac
		if [ "$(kv cron_off)" = "1" ]; then
			ge "$(kv cron_job)" 1 && ok "$name: WP-Cron off and a system cron job exists" || bad "$name: DISABLE_WP_CRON is on but no system cron job for it"
		else
			warn "$name: DISABLE_WP_CRON is not set (agreed: off, with a system cron job every 5 minutes)"
		fi
		[ "$(kv redis_plugin)" = "yes" ] && { [ "$(kv redis_prefix)" != "undefined" ] && ok "$name: Redis cache active, prefix $(kv redis_prefix)" || bad "$name: Redis plugin active without WP_REDIS_PREFIX (three sites share one socket)"; } || info "$name: Redis cache plugin not active"
		info "$name: mcity-search active: $(kv search_plugin)"
	done
	[ "$found" -gt 0 ] || info "no WordPress installation found yet (expected before the restore)"
	info "reminder: the web PHP values (max_input_vars, memory, execution time) are checked in the panel, not here"
}

remote_checks() {
	for t in dig curl openssl; do command -v "$t" >/dev/null 2>&1 || { bad "$t is missing (WSL: sudo apt install dnsutils curl openssl)"; return; }; done
	info "phase=$PHASE (pre: before the DNS switch, post: after)  server=$SERVER_IP"

	sec "DNS for $DOMAIN"
	ns=$(dig +short NS "$DOMAIN" </dev/null | sort | tr '\n' ' ')
	[ -n "$ns" ] && info "NS: $ns" || bad "no NS answer for $DOMAIN"
	for h in $HOSTS; do
		a=$(dig +short A "$h" </dev/null | head -3 | tr '\n' ' ')
		ttl=$(dig +noall +answer A "$h" </dev/null | awk 'NR==1{print $2}')
		if [ "$PHASE" = "post" ]; then
			case "$a" in *"$SERVER_IP"*) ok "$h -> $SERVER_IP" ;; *) bad "$h -> ${a:-nothing} (expected $SERVER_IP)" ;; esac
		else
			case "$a" in *"$SERVER_IP"*) warn "$h already points to $SERVER_IP" ;; *) info "$h -> ${a:-nothing} (old site, as expected before the switch)" ;; esac
			ge "$ttl" 1 && { [ "$ttl" -le 600 ] && ok "$h TTL ${ttl}s" || warn "$h TTL ${ttl}s (ask SPD to lower it to 300 or less one day before)"; }
		fi
	done

	sec "Mail records (must not change in the switch)"
	mx=$(dig +short MX "$DOMAIN" </dev/null | sort | tr '\n' ';')
	[ -n "$mx" ] && info "MX: $mx" || bad "no MX for $DOMAIN"
	dig +short TXT "$DOMAIN" </dev/null | grep -qi 'v=spf1' && ok "SPF record present" || warn "no SPF record"
	dig +short TXT "_dmarc.$DOMAIN" </dev/null | grep -qi 'v=DMARC1' && ok "DMARC record present" || warn "no DMARC record"
	info "save this section's output before the switch and compare after it: MX, SPF and DKIM must be identical"

	sec "HTTPS directly on the new server (SNI, before DNS)"
	for h in $HOSTS; do
		cert=$(echo | openssl s_client -connect "$SERVER_IP:443" -servername "$h" 2>/dev/null | openssl x509 -noout -subject -enddate 2>/dev/null | tr '\n' ' ')
		if [ -z "$cert" ]; then bad "$h: no certificate answer from $SERVER_IP:443"; continue; fi
		if echo | openssl s_client -connect "$SERVER_IP:443" -servername "$h" 2>/dev/null | openssl x509 -noout -checkhost "$h" 2>/dev/null | grep -q 'does match'; then
			if echo | openssl s_client -connect "$SERVER_IP:443" -servername "$h" 2>/dev/null | openssl x509 -noout -checkend 2592000 >/dev/null 2>&1; then ok "$h: certificate matches, valid 30+ days"; else warn "$h: certificate matches but expires within 30 days"; fi
		else
			bad "$h: certificate does not cover this name ($cert)"
		fi
		code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$h:443:$SERVER_IP" "https://$h/" </dev/null 2>/dev/null)
		info "$h: HTTP $code (through $SERVER_IP)"
	done

	if [ "$PHASE" = "post" ]; then
		sec "HTTPS through real DNS"
		for h in $HOSTS; do
			out=$(curl -s -o /dev/null -w '%{http_code} %{ssl_verify_result}' --max-time 20 "https://$h/" </dev/null 2>/dev/null)
			case "$out" in
				2*" 0"|3*" 0") ok "$h: $out (HTTP code, TLS ok)" ;;
				*) bad "$h: '$out' (expected 2xx/3xx and TLS 0)" ;;
			esac
		done
	fi
}

main "$@"
exit $?
