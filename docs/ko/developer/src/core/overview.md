# GNU social 코어 내부 개요

GNU social의 실행은 `public/index.php`에서 시작합니다. 웹 서버가 모든 요청에 대해 이 파일을 부릅니다. `public`에 있는 파일에 대한
요청이 아니면 웹 서버가 모두 이곳으로 보냅니다.

`index` 스크립트는 Symfony 프레임워크와 social 자체의 초기화를 맡습니다. `config/bootstrap.php`는 `.env`와 `.env.*`에서 환경을 읽고
몇 가지 상수를 정의합니다. `index` 스크립트는 `src/Kernel.php`에 정의된 `Kernel` 객체를 만듭니다. 여기서부터 우리가 제어하는 코드가
시작되며, Symfony 프레임워크가 알맞은 때에 그 함수를 부릅니다. 그중 하나인 `configureContainer`는 `social.yaml`, 각 모듈의
`config.yaml`, `social.local.yaml`을 읽습니다. 이 파일은 뒤에서 다시 다룹니다.

### 서비스 등록

다음으로 Symfony 프레임워크가 [`kernel.request`](https://symfony.com/doc/current/reference/events.html#kernel-request)나
`console.command` 이벤트에서 `src/Core/GNUsocial.php` 클래스의 인스턴스를 만듭니다. 문서에서는 앞의 이벤트를 이렇게 설명합니다.

> 이 이벤트는 Symfony에서 컨트롤러가 정해지기 전, 아주 이른 시점에 전달됩니다. 요청에 정보를 추가하거나, 응답을 일찍 돌려주어
> 요청의 처리를 멈추는 데 유용합니다.

뒤의 이벤트는 `bin/console` 스크립트를 쓸 때 발생합니다.

두 경우 모두 `initialize` 함수를 부르며, 이 함수는 로그, 이벤트, 번역 같은 서비스의 정적 참조를 만듭니다. 그래서 이 서비스들을 정적
함수 호출로 쓸 수 있습니다. 프레임워크가 권하는 방법보다 훨씬 간결하고 쓰기 쉽습니다. 이 함수는 모든 컴포넌트와 플러그인도
불러옵니다. V2와 마찬가지로 이들은 코어 코드에 직접 연결되지 않은 모듈이며, 코드 여러 곳에서 내보내는 이벤트를 처리해 각각 내부
기능과 선택 기능을 구현합니다.

### 데이터베이스 정의

`Kernel`로 돌아가면, Symfony 프레임워크가 `build` 함수를 부르며 여기서 '컴파일러 패스'를 등록할 수 있습니다. 우리는
`App\DependencyInjection\Compiler\SchemaDefDriver`와 `App\DependencyInjection\Compiler\ModuleManagerPass`를 등록합니다. 앞의 것은
Doctrine에 새 '메타데이터 드라이버'를 추가합니다. 메타데이터 드라이버는 데이터베이스 정의를 불러오는 일을 맡습니다. V2와 같은
방법을 유지해, 각 '엔티티'에는 데이터베이스 정의를 배열로 돌려주는 정적 함수 `schemaDef`가 있습니다. 뒤의 것은 모듈(컴포넌트와
플러그인)을 불러옵니다.

데이터베이스 정의는 `Doctrine\Persistence\Mapping\Driver\StaticPHPDriver`를 확장한 `SchemaDefDriver` 클래스가 처리합니다. Symfony
프레임워크는 엔티티마다 `loadMetadataForClass` 함수를 부릅니다. 여기서 `schemaDef` 함수를 불러 배열로 된 정의를 Doctrine의 내부
표현으로 옮깁니다. `ModuleManagerPass`도 이 클래스로 각 모듈의 엔티티 정의를 불러옵니다. 또 모듈의 이벤트 처리기를 찾아
`var/cache/module_manager.php`에 기록합니다.

### 라우팅

다음은 `src/Core/Router.php`에 정의된 `Router`입니다. `src/Routes/*.php`의 파일을 모두 불러와 정적 메서드 `load`를 부른 다음, 모듈을
위해 `AddRoute` 이벤트를 내보냅니다. 라우트는 V2의 `connect`와 비슷한 인터페이스로 정의하지만, 첫 인자로 식별자가 하나 더 필요합니다.
이 식별자는 각 라우트의 URL을 만드는 데 쓰입니다. 라우트는 URL 경로를 컨트롤러에 연결합니다. 인자를 받을 수도 있으며, 컨트롤러의
`__invoke` 메서드나 지정한 메서드로 전달됩니다. 컨트롤러는 `src/Controller/`, `plugins/*/Controller`, `components/*/Controller`에
정의되어 있으며, 요청을 처리하고 Symfony의 `Response` 객체나 그것으로 변환될 배열을 돌려줍니다.

이 배열의 변환은 우리가 쓰는 이벤트를 내보내는 일 등과 함께 `App\Core\Controller`가 맡습니다. 컨트롤러가 돌려준 내용을 HTML이나 JSON
등 요청받은 형식으로 응답하는 일도 합니다.

### 처음부터 끝까지

나머지는 Symfony 프레임워크가 처리합니다. HTTP 요청에서 `Request` 객체를 만들고, 알맞은 라우트를 찾아 그 컨트롤러를 부르는
`App\Core\Controller`가 그에 맞는 `Response`를 만듭니다.

### 성능

이 모든 일이 요청마다 일어나므로, 할 일이 많아 너무 느릴 것처럼 보입니다. 다행히 Symfony에는 코드 경로를 캐시하고 최적화하는
'컴파일러'가 있습니다. 운영 모드에서는 명령으로 실행하고, 개발 모드에서는 파일이 바뀌었으면 요청마다 처리합니다. 성능에는 영향을
주지만 개발은 훨씬 쉬워집니다. 모듈을 불러온 결과도 캐시합니다. 운영 모드에서 코드나 설정을 바꾼 뒤에는 `bin/console cache:clear`로
다시 만들어야 합니다.
