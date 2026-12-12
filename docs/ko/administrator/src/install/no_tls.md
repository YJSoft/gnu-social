## TLS/SSL 없이 쓰기

무엇을 하는지 잘 아는 경우가 아니라면 권하지 않습니다. Tor 네트워크에서 노드를 쓰려는 경우는 예외입니다.

`nginx` 컨테이너는 항상 TLS를 쓰므로, `mixed`를 고르고 `nginx`와 `certbot`의 선택을 해제하거나, Docker를 쓰지 않는다면 `external`을
고르고 웹 서버를 직접 설정하세요. 그런 다음 `site: ssl`을 `never`로 둡니다. [설정](../configuration.md)을 참고하세요.
