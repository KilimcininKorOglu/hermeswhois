.PHONY: lint test-migrations update-suffixes update-rdap
lint:
	@for file in *.php; do php -l "$$file" || exit 1; done
	lizard -C 10 -w *.php js/app.js

# Needs Docker. It starts its own MySQL 9 and MariaDB 11.4 and removes them at the end.
test-migrations:
	bash .github/tests/migrations.sh

# The list replaces the old file only after a complete download.
update-suffixes:
	curl -fsS -o public_suffix_list.dat.new https://publicsuffix.org/list/public_suffix_list.dat
	tail -5 public_suffix_list.dat.new | grep -q '===END PRIVATE DOMAINS==='
	mv public_suffix_list.dat.new public_suffix_list.dat

# RFC 9224 asks clients to keep a copy of this list instead of a download on every lookup.
update-rdap:
	curl -fsS -o rdap_servers.json.new https://data.iana.org/rdap/dns.json
	php -r 'exit(isset(json_decode(file_get_contents("rdap_servers.json.new"), true)["services"][0][1]) ? 0 : 1);'
	mv rdap_servers.json.new rdap_servers.json
