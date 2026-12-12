## TLS/SSL 설정

대부분의 경우 유효한 인증서를 설정하고 TLS/SSL을 써야 합니다. Tor 네트워크를 쓰려는 경우는 예외입니다.

Docker 컨테이너를 쓴다면 `bin/configure` 스크립트가 알아서 설정할 수 있습니다. 그렇지 않다면
[certbot](https://certbot.eff.org/)과 [Let's Encrypt](https://letsencrypt.org/)를 권합니다.

다른 방법도 있습니다. 직접 가진 (자체 서명이 아닌) 인증서를 쓰거나, HTTP 연결을 HTTPS로 바꿔 주는(권하지 않습니다) 또는 HTTPS 연결을
HTTPS로 이어 주는 프록시 서비스를 쓸 수 있습니다. 프록시를 쓴다면 제공 업체의 안내를 따르세요. 보통은 자체 서명 인증서를 쓰게 되며,
설정 스크립트로 만들 수 있습니다.

### 메일 서버

GNU social은 비밀번호 재설정과 주소 확인, 그리고 켜 두었다면 알림을 위해 이메일을 보냅니다. 보내는 방법은 `.env.local`의
`MAILER_DSN`으로 정합니다. `sendmail://default`는 이 컴퓨터의 메일 서버를, `smtp://user:password@mail.example.net:587`은 다른 메일
서버를 씁니다. 나머지는 [Symfony 문서](https://symfony.com/doc/current/mailer.html#transport-setup)를 참고하세요.

메일 서버의 도메인이 노드와 다르면 메일 서버용 인증서도 따로 있어야 합니다.

### 직접 가진 인증서 쓰기

Let's Encrypt나 Docker 컨테이너를 쓰지 않으려면 `mixed`를 고르고 `certbot` 서비스의 선택을 해제하거나 `external`을 고르세요.

`nginx` 컨테이너를 쓴다면 인증서와 키를 `docker/certbot/.files/live/$HOSTNAME/` 폴더에 `fullchain.pem`과 `privkey.pem`으로 넣으세요.
`$HOSTNAME`은 `social.yourdomain`처럼 노드에 쓸 이름입니다. 그런 다음 `docker compose restart nginx`로 다시 시작합니다. 인증서를
갱신한 뒤에도 똑같이 하세요.

다른 서버는 유효한 인증서만 받아들이므로, 자체 서명 인증서로는 연합할 수 없습니다.
