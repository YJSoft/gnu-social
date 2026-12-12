# 업그레이드

보안 수정과 새 기능을 위해 최신 상태를 유지할 것을 강력히 권합니다. 먼저 [백업](./backups.md)하세요.

[패키지](./install/packages.md#upgrading), [Docker 이미지](./install/docker_image.md#upgrading),
[소스와 Docker](./install/docker_shell.md#upgrading)는 방법이 다릅니다. 그 밖에는 파일의 소유자로 다음을 실행합니다.

```sh
git pull
composer install --no-dev
php bin/console cache:clear
php bin/console app:install # 데이터베이스를 업그레이드하고 캐시를 비웁니다
```

그런 다음 root로, 이전 코드를 계속 실행하는 것을 다시 시작합니다.

```sh
systemctl restart php8.4-fpm social-worker
systemctl restart social-streaming # 쓰고 있다면
```

2026년 12월 전의 버전에는 PHP의 `vips` 모듈이 필요했습니다. 이제는 `ffi`를 쓰며,
[PHP-FPM에서 켜야](./install/no_docker_shell.md#php-modules) 합니다.

`app:install`이 노드를 설치하기 전의 변경 사항까지 적용하려 한다면, 이미 적용되어 있다고 알려 주세요.
`php bin/console doctrine:migrations:sync-metadata-storage`를 실행한 다음
`php bin/console doctrine:migrations:version --add --all`을 실행합니다.
