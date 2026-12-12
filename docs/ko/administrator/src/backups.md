# 백업

GNU social에는 백업 기능이 따로 없습니다. 다음을 보관하세요.

 - 데이터베이스: `pg_dump --format=custom social > social.dump`
 - `file`: 사람들이 올린 파일, 커스텀 이모지, 애플리케이션용 키
 - `.env.local`과 `social.local.yaml`: 설정입니다. 비밀번호와 키가 들어 있으니 공개되지 않게 하세요

다른 서버가 내 서버를 알아보는 데 쓰는 키는 데이터베이스에 있고, 일부는 `APP_SECRET`에서 파생됩니다. 이것들 없이 복원한 노드는
같은 노드가 아닙니다.

Redis에는 사본만 있으므로 백업할 필요가 없습니다. 백업을 복원한 뒤에는 `redis-cli flushdb`로 비우세요.
