# 모듈에 설정 추가하기

## 재사용성과 사용성 사이의 절충

> 인터페이스가 일반적일수록 재사용성은 커지지만, 그만큼 복잡해져서 쓰기는 어려워집니다.

설정을 통해 타협점을 찾는 것이 좋을 때가 많습니다.

## 모듈의 설정

기본 설정은 `plugins/Name/config.yaml`에 둡니다. 첫 단계는 모듈의 이름을 소문자로 쓴 것입니다. `FirstSecond`라면
`firstsecond`입니다.

```yaml
parameters:
  name:
    setting: 42
```

`Common::config('name', 'setting')`으로, 템플릿에서는 `config('name', 'setting')`으로 읽습니다.

노드를 운영하는 사람은 `social.local.yaml`에서 바꿀 수 있습니다.

```yaml
parameters:
  locals:
    name:
      setting: 1337
```

*사이트 설정*에도 나오게 하려면 `App\Util\Form\SiteSettings::categories()`에 추가하세요.
