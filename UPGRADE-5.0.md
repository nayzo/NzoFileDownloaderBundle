Upgrade from 4.x to 5.0
=======================

Version 5 streams local and remote files, restricts relative paths to `public/`, and generates download headers with Symfony.

Requirements
------------

- PHP 8.1 or later with `ext-fileinfo`
- Symfony 6.4, 7 or 8

If you cannot meet these requirements, stay on version 4: `composer require nzo/file-downloader-bundle:^4.3`. `ext-curl` is now optional.

1. Return the local response to Symfony
---------------------------------------

`readFile()`, `readFileFromAbsolutePath()`, `downloadFile()` and `downloadFileFromAbsolutePath()` now return a `BinaryFileResponse`. It is still a `Response`, so most controllers do not need to change. If you call `getContent()` on it, it returns `false` instead of the bytes. To test the body, capture `sendContent()` or use an HTTP client. To read bytes in your application, open the file separately.

Local responses use the detected media type, or `application/octet-stream` when it is unknown, instead of `application/force-download`. The `Content-Disposition` header controls whether the file is an attachment. Update tests that depend on the old header formatting: Symfony can omit unnecessary quotes and adds `filename*` when needed for UTF-8.

Local responses now include `Last-Modified` and retain the `Cache-Control: no-cache, private` default from version 4. Add `no-store` to the response for sensitive documents that private caches should not store.

2. Review paths and filenames
-----------------------------

- `readFile()` and `downloadFile()` take paths relative to `%kernel.project_dir%/public`, with no leading slash. A path or symlink that resolves outside that directory is rejected. Use an absolute-path method with an application-controlled path if you intend to serve a file outside `public/`.
- Absolute-path methods no longer accept relative paths. Stream wrapper paths are not accepted. Use the exact filename, without an extra trailing slash or `#`.
- A missing, unreadable or rejected path raises `Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException`. If it should produce an HTTP 404, translate it in the controller as shown in the [README](README.md). Empty files and files containing only `0` can now be served.
- A download name must be a plain UTF-8 filename without path separators or control characters. Invalid names raise `InvalidArgumentException`. A file extension is no longer required.

3. Set a status and media type on your streamed responses
--------------------------------------------------------

`downloadStreamedResponse()` keeps the supplied status and `Content-Type`, rather than forcing a 200 response with `application/force-download`. If you leave the type out, it sets `application/octet-stream`.

4. Check remote URLs and destinations
-------------------------------------

- Remote methods use a dedicated Symfony HttpClient. They do not inherit application-wide defaults such as `Authorization` or `Cookie` headers. Configure a separate client and pass it to the optional constructor argument if you need custom transport settings.
- The URL must be HTTP or HTTPS without credentials in the URL. Pass credentials in the request headers, using a trusted HTTPS URL. Redirects are not followed. If a configured source redirects, update it to the trusted final URL.
- Both download methods require an absolute local destination under an existing directory and an HTTP 200 response. They no longer write error bodies or truncate an existing file when a transfer fails or is canceled. Empty HTTP 200 bodies are valid.
- A successful download replaces the destination with a new file. Its permissions come from the temporary file, typically `0600` on Unix, rather than from the previous destination. Set permissions explicitly after the download if other users or services need to read it.
- `downloadFileFromUrlWithCurl()` remains available for existing callers. It delegates to `downloadFileFromUrl()` and no longer forces a specific transport.
- The fourth argument to `downloadFileFromUrl()`, `$customUser`, now sets the full `User-Agent`. If omitted or empty, the HTTP client supplies its default instead of a Firefox impersonation string.
- `getFileTypeWithoutDownload()` now sends HEAD instead of GET and returns a lowercase media type without parameters. Servers that do not support HEAD may now give `null`. `getFileExtensionFromUrl()` still checks the URL path first, with the returned extension now in lowercase.

5. If you extend the bundle's classes
-------------------------------------

`FileDownloader` now declares native types on all its public methods and accepts an optional `HttpClientInterface` after `$projectDir`. Match the new signatures in subclasses. The original constructor call with just `$projectDir` still works.

`NzoFileDownloaderBundle` extends `AbstractBundle` and registers services in PHP. `DependencyInjection\NzoFileDownloaderExtension` and `Resources/config/services.yaml` have been removed. The `nzo_file_downloader` service ID and the `FileDownloader` autowiring alias are unchanged.
