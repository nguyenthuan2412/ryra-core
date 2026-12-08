# File storage (Filesystem)

Filesystem uses [Flysystem](https://flysystem.thephpleague.com/) below. Thanks to that, the same code can save files on the server (local) or on S3 / MinIO.

## 1. Configuration

File [config/filesystems.php](../../config/filesystems.php). Each **disk** is a storage location:

| Disk | Driver | Where to save |
|------|--------|-----------|
| `local` (default) | `local` | `storage/public/`, accessible via URL `APP_URL/public/...` |
| `s3` | `s3` | Bucket S3 / MinIO according to variables `AWS_*` |

```dotenv
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=ap-southeast-1
AWS_BUCKET=my-bucket
AWS_URL=https://my-bucket.s3.amazonaws.com
AWS_ENDPOINT=                      # Fill in when using MinIO, for example http://minio:9000
AWS_USE_PATH_STYLE_ENDPOINT=false  # true when using MinIO
```

To add a disk, add an entry to the array `disks` with `driver` as `local` or `s3`.

## 2. Read/write files

```php
use Ryra\Core\Filesystem\Facade\Filesystem;

// Default disk
Filesystem::write('reports/2026.txt', 'content');
Filesystem::read('reports/2026.txt');
Filesystem::fileExists('reports/2026.txt');
Filesystem::delete('reports/2026.txt');

// Specific disk
$s3 = Filesystem::disk('s3');
$s3->write('avatars/1.jpg', $binary);
```

Function list:

| Function | Description |
|-----|-------|
| `write($path, $contents)` | Write content (create new or overwrite) |
| `writeStream($path, $resource)` | Record from stream, used for large files |
| `read($path)` | Read full content |
| `readStream($path)` | Read as stream |
| `fileExists($path)` / `directoryExists($path)` / `has($path)` | Check existence |
| `delete($path)` / `deleteDirectory($path)` | Delete |
| `createDirectory($path)` | Create folder |
| `move($from, $to)` / `copy($from, $to)` | Move/copy |
| `fileSize($path)` / `mimeType($path)` / `lastModified($path)` | File information |
| `publicUrl($path)` | The file's public URL |
| `temporaryUrl($path, $expiresAt)` | Limited temporary URL (S3 only) |
| `path($path)` | Absolute path on disk (disk `local` only) |

```php
$url = Filesystem::publicUrl('avatars/1.jpg');
// local: http://localhost:9090/public/avatars/1.jpg

$url = Filesystem::disk('s3')->temporaryUrl('invoices/1.pdf', now()->addMinutes(15));
```

## 3. Save user uploaded files

```php
use Ryra\Core\Http\Request;

#[Post(uri: 'avatar')]
public function upload(Request $request): JsonResponse
{
    $file = $request->file('avatar');   // ?UploadedFile

    // Method 1: move to storage/public/avatars, random file name
    $path = $file->move('avatars');                  // '/avatars/66f1c2a3b4d5e.jpg'
    $path = $file->move('avatars', 'user-1.jpg');    // name the file yourself

    // Method 2: push to S3
    Filesystem::disk('s3')->writeStream(
        'avatars/' . uniqid() . '.' . $file->getClientOriginalExtension(),
        fopen($file->getPathname(), 'r'),
    );

    return Response::json(['url' => Filesystem::publicUrl($path)]);
}
```

You should check the file in the DTO with the rules `IsFile`, `IsImage`, `IsMimeType`, `IsExtension`, `IsSize` (see [dto.md](dto.md)), instead of checking it yourself in the controller.

## 4. Remember

- Paths in functions are calculated **from the root directory of the disk**, not from the project root directory.
- Files in `storage/public/` are served directly by Swoole at the URL `/public/...`. Do not save sensitive files here.
