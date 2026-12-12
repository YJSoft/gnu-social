# GNU social 개발자 안내서

이 책은 GNU social 코드에 기여하는 방법을 알려 줍니다.

모듈 시스템과 구조를 먼저 소개하고, 플러그인을 개발하는 과정을 설명한 다음, 더 깊이 기여하려는 사람을 위해 GNU social의 내부를
다룹니다.

# 시작하려면 필요한 것

 - 동작하는 [Docker](https://www.docker.com/)와 [`docker compose`](https://docs.docker.com/compose/). 제공하는
   [도구](./tools.md)는 이 환경에 맞춰져 있습니다

또는

 - PHP 8.2 이상과 [Composer](https://getcomposer.org), 그리고 적어도 [nginx](https://nginx.org/) 같은 웹 서버와
   [PostgreSQL](https://www.postgresql.org/) 데이터베이스
 - 하려는 일에 따라 [redis](https://redis.io/) 같은 캐시 시스템

이것들을 설정하는 방법은 [시스템 관리자 안내서](../administrator/)에 있습니다.

이 책은 프로그래밍을 이미 알고 있다고 가정합니다. 그렇지 않다면
[학습 자료](https://www.gnusocial.rocks/soc/study_resources.html)로 시작하세요.

# 다른 문서도 개발자에게 똑같이 중요합니다

[사용자](../user/) 문서는 흔한 사용 방법과 맞춤 설정, 이미 있는 기능을 소개합니다.

[관리자](../administrator/) 문서는 GNU social 서버를 설치하고 관리하는 방법을 차례로 설명합니다. 자유 네트워크의 노드로 쓰든, 회사
안의 인트라넷 소셜 네트워크로 쓰든 도움이 됩니다.

[디자이너](../designer/) 문서는 디자인 원칙과 디자인 언어를 자세히 다룹니다. 새 플러그인을 만들거나 새 테마의 바탕으로 삼을 때
유용합니다.

# 테스트

무언가를 어떻게 쓰는지 찾고 있다면 `tests` 디렉터리를 보세요. 단위 테스트는 주석이 잘 달려 있고 범위가 넓으며, 모든 사용 상황을
다루려고 합니다.
