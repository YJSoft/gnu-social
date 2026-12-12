
# docker-compose is the name of the old version
COMPOSE = $(shell docker compose version > /dev/null 2>&1 && echo docker compose || echo docker-compose)
TOOLING = cd docker/tooling && $(COMPOSE)

args = `arg="$(filter-out $@,$(MAKECMDGOALS))" && echo $${arg:-${1}}`

%:
	@:

.PHONY:
	@if ! docker info > /dev/null; then echo "Docker does not seem to be running"; exit 1; fi

up: .PHONY
	$(COMPOSE) up -d

down: .PHONY
	$(COMPOSE) down

redis-shell:
	$(COMPOSE) exec redis sh -c 'redis-cli'

php-shell: .PHONY
	$(COMPOSE) exec php sh -c 'cd /var/www/social; sh'

psql-shell: .PHONY
	$(COMPOSE) exec db sh -c "psql -U postgres social"

database-force-nuke:
	$(COMPOSE) stop worker streaming \
	&& $(COMPOSE) exec php sh -c "cd /var/www/social; su-exec www-data php bin/console doctrine:database:drop --force && su-exec www-data php bin/console doctrine:database:create && social install" \
	&& $(COMPOSE) up -d

database-force-schema-update:
	$(COMPOSE) exec php sh -c "/var/www/social/bin/console doctrine:schema:update --dump-sql --force"

tooling-docker-up: .PHONY
	@$(TOOLING) up -d --build --wait php db redis

tooling-docker-down: .PHONY
	$(TOOLING) down

test: tooling-docker-up
	@$(TOOLING) exec php /var/tooling/coverage.sh $(call args,'')

test-database-force-nuke: tooling-docker-up
	$(TOOLING) exec php sh -c 'cd /var/www/social; bin/console doctrine:database:drop --force'

tooling-php-shell: tooling-docker-up
	$(TOOLING) exec php sh

test-accesibility: tooling-docker-up
	$(TOOLING) run pa11y /accessibility.sh

cs-fixer: tooling-docker-up
	@bin/php-cs-fixer $${CS_FIXER_FILE}

doc-check: tooling-docker-up
	bin/php-doc-check

phpstan: tooling-docker-up
	bin/phpstan

remove-var:
	rm -rf var/*

remove-file:
	sudo rm -rf file/*

flush-redis-cache:
	$(COMPOSE) exec redis sh -c 'redis-cli flushall'

install-plugins:
	$(COMPOSE) exec php /var/www/social/bin/install_plugins.sh

update-dependencies:
	$(COMPOSE) exec php sh -c 'cd /var/www/social && composer update'

update-autocode:
	$(COMPOSE) exec php sh -c 'cd /var/www/social && bin/update_autocode'

backup-actors:
	$(COMPOSE) exec db \
	sh -c 'su postgres -c "mkdir -p /tmp/backup"' && \
	$(COMPOSE) exec php \
	sh -c "cd /var/www/social && bin/console doctrine:query:sql \"\
	copy actor to '/tmp/backup/actor.csv';\
	copy local_user to '/tmp/backup/local_user.csv';\
	copy local_group to '/tmp/backup/local_group.csv';\
	\
	copy activitypub_actor to '/tmp/backup/ap_actor.csv';\
	copy activitypub_rsa to '/tmp/backup/ap_rsa.csv';\
	\
	copy actor_subscription to '/tmp/backup/actor_subscription.csv';\
	copy group_member to '/tmp/backup/group_member.csv';\
	\
	copy feed to '/tmp/backup/feed.csv';\
	copy (SELECT 'ALTER SEQUENCE ' || c.relname || ' RESTART WITH ' || nextval(c.relname::regclass) || ';'\
	FROM pg_class c WHERE c.relkind = 'S') to '/tmp/backup/sequences';\"" && \
	mkdir -p /tmp/social-sql-backup && \
	$(COMPOSE) cp db:/tmp/backup/. /tmp/social-sql-backup

restore-actors:
	$(COMPOSE) cp /tmp/social-sql-backup/. db:/tmp/backup
	$(COMPOSE) exec db sh -c 'chown postgres /tmp/backup' && \
	$(COMPOSE) exec php \
	sh -c "cd /var/www/social && bin/console doctrine:query:sql \"\
	copy actor from '/tmp/backup/actor.csv';\
	copy local_user from '/tmp/backup/local_user.csv';\
	copy local_group from '/tmp/backup/local_group.csv';\
	\
	copy activitypub_actor from '/tmp/backup/ap_actor.csv';\
	copy activitypub_rsa from '/tmp/backup/ap_rsa.csv';\
	\
	copy actor_subscription from '/tmp/backup/actor_subscription.csv';\
	copy group_member from '/tmp/backup/group_member.csv';\
	\
	copy feed from '/tmp/backup/feed.csv';\
	`cat /tmp/social-sql-backup/sequences`\""

force-nuke-everything: down remove-var remove-file up flush-redis-cache database-force-nuke install-plugins

force-delete-content: backup-actors force-nuke-everything restore-actors
