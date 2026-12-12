# 첨부 파일, 파일, 섬네일, 링크

GNU social에서 첨부 파일은 누군가 올린 파일이나 다른 서버에서 복사한 파일입니다. 첨부 파일과 글 안의 링크는 Attachment 컴포넌트와
Link 컴포넌트에 있습니다.

## 파일

### 저장

모든 정보를 데이터베이스에 저장할 필요는 없습니다. 큰 데이터는 보통 저장 공간에 둡니다. GNU social에서 가장 흔히 쓰는 두 가지 파일
추상화는 `App\Util\TemporaryFile`과 `Symfony\Component\HttpFoundation\File\UploadedFile`입니다.

`UploadedFile`은 Symfony의 클래스이며, 파일을 올리는 입력란이 있는 양식을 다룰 때 만나게 됩니다. `TemporaryFile`은 아직 영구적이지 않은,
즉 저장소로 옮길 준비가 되지 않은 파일을 GNU social이 다루는 방법입니다.

따라서 `Attachment` 엔티티는 내용을 저장하지 않고 가리키기만 합니다.

#### 예

`ImageEncoder` 플러그인은 다음과 같이 임시 파일을 만들어, 변경을 확정하기 전에 트랜잭션처럼 이미지를 다룹니다.

```php
// TemporaryFile handles deleting the file if some error occurs
$temp = new TemporaryFile(['prefix' => 'image', 'suffix' => $extension]);

$image = Vips\Image::newFromFile($file->getRealPath(), ['access' => 'sequential']);
$image = $image->crop(left: 0, top: 0, width: $image->width, height: $image->height);
$image->writeToFile($temp->getRealPath());

// Replace original file with the sanitized one
$temp->commit($file->getRealPath());
```

여기서 하는 일은 다음과 같습니다.
1. 임시 파일 `$temp`를 만듭니다
2. `$file`을 메모리에서 바꾼 `$image`를 `$temp`에 씁니다
3. 그런 다음에야 `$temp`의 변경을 `$file`의 위치에 확정합니다

2에서 무언가 실패했을 때 바로 썼다면 입력 `$file`이 망가질 수 있습니다. 이 경우에는 성능을 위해 대부분의 작업이 메모리에서
일어나지만, 저장소에서 작업할 때도 `TemporaryFile`은 매우 유용합니다.

## HTTP로 파일 돌려주기

파일을 저장해도, 바꾸거나 만든 파일을 클라이언트에 보여 줄 수 없다면 쓸모가 없습니다. 이를 위해 `App\Core\GSFile`이 있습니다.

### 예

```php
public function avatar_view(Request $request, int $actor_id, string $size): Response
{
    $res = \Component\Avatar\Avatar::getAvatarFileInfo($actor_id, $size);
    return GSFile::sendFile($res['filepath'], $res['mimetype'], $res['title'], disposition: 'inline');
}
```

간단합니다.

### 첨부 파일: 데이터베이스에 참조 저장하기

마지막으로, 저장한 파일을 가리킬 방법이 필요합니다. GNU social에서는 그 표현이 `Component\Attachment\Entity\Attachment`입니다. 글이
`Attachment`를 가리킨다면 `AttachmentToNote` 엔티티로 연결합니다.

> **중요:** 코어는 파일의 해시를 구해 `Attachment`를 재사용합니다. 따라서 저장소에서 파일을 지울 때는 정말로 지워도 되는지 확인해야
> 합니다.

`GSFile::storeFileAsAttachment`는 파일의 형식이 허용되는지 확인하고, 저장한 다음 `Attachment`를 돌려줍니다. 새것이거나, 같은 파일이
이미 있었다면 그것입니다. 데이터베이스에 저장하는 일은 여러분의 몫입니다.

```php
Event::handle('EnforceUserFileQuota', [$file->getSize(), $actor->getId()]);
$attachment = GSFile::storeFileAsAttachment($file);
DB::persist($attachment);
DB::persist(AttachmentToNote::create(['attachment_id' => $attachment->getId(), 'note_id' => $note->getId(), 'title' => $file->getClientOriginalName()]));
DB::flush();
```

글을 올릴 때는 `Component\Posting\Posting::storeLocalNote`가 이 일과 나머지를 모두 합니다.

#### 첨부 파일 없애기

첨부 파일을 지우는 것은 보통의 엔티티를 지우는 것과 다르므로, 멤버 함수 `kill()`을 부르세요. 생명 수를 하나 줄이고, 모든 생명을 잃었을
때만 지웁니다.

## 섬네일

`Attachment`마다 크기별로 `AttachmentThumbnail`을 가질 수 있습니다. `$attachment->getThumbnail('small')`은 섬네일을 돌려주며, 없으면
만듭니다. 만들 수 있는 플러그인이 없으면 `null`입니다. 크기는 `small`, `medium`, `big`입니다.

섬네일은 `ImageEncoder`나 `VideoEncoder`처럼 `FileResizerAvailable`을 처리하는 플러그인이 만듭니다. 픽셀 크기와 형식은
[설정](../administrator/configuration.html#thumbnail)에 있습니다.

파일과 섬네일의 주소에는 그것이 든 글이 포함됩니다. 그래서 글을 볼 수 있는 사람만 파일도 볼 수 있습니다. `getUrl`과
`getThumbnailUrl`이 글을 요구하는 이유입니다.

## 결합도와 복잡성 사이의 절충

Attachment 엔티티에는 `width`와 `height`처럼 꽤 구체적인 필드가 있습니다. 첨부 파일에 따라 `width`를 노래의 표지 이미지에 쓸 수도 있고,
쓰지 않고 null로 둘 수도 있습니다. 노래 미리 듣기라면 `width`를 길이에 쓰고 `height`는 null로 둘 수도 있습니다. ImageEncoder 플러그인이
ImageAttachment와 ImageAttachmentThumbnail 엔티티를 만들고 이런 세부 사항을 플러그인으로 옮길 수도 있었습니다. 하지만 그러면
데이터베이스 요청이 늘고, 무거워지고, 읽기 어려워집니다. 저장 공간을 조금 낭비하는 것일 수도 있지만 그렇더라도 미미합니다. 처리
비용과 이해하기 쉬움이 저장 비용보다 중요합니다.

## 링크

`Component\Link\Entity\Link`는 글 안의 주소와 그 형식을 나타냅니다. `Link::getOrCreate($url)`은 형식을 서버에 물어보므로 시간이 걸릴 수
있습니다.

글에 링크가 있으면 `NewLinkFromNote`가 나오고, 다음이 처리합니다.

 - `Embed`: 페이지. 제목, 설명, 이미지를 찾습니다
 - `StoreRemoteMedia`: 파일. 사본이나 섬네일을 저장합니다

링크에 무언가를 보여 주려면 `ViewLink`를 처리하세요.
