<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\JoplinNC\Tests\Unit;

use OCA\JoplinNC\Service\JoplinServerException;
use OCA\JoplinNC\Service\WebDavClient;
use PHPUnit\Framework\TestCase;

class WebDavClientTest extends TestCase {
	private const LISTING = <<<'XML'
<?xml version="1.0"?>
<d:multistatus xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns" xmlns:oc="http://owncloud.org/ns">
 <d:response>
  <d:href>/remote.php/dav/files/alice/Joplin%20Notes/</d:href>
  <d:propstat><d:prop><d:getetag>"root"</d:getetag><d:getlastmodified>Wed, 17 Dec 2026 10:00:00 GMT</d:getlastmodified><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
 </d:response>
 <d:response>
  <d:href>/remote.php/dav/files/alice/Joplin%20Notes/a0000000000000000000000000000001.md</d:href>
  <d:propstat><d:prop><d:getetag>"etag-1"</d:getetag><d:getlastmodified>Wed, 17 Dec 2026 10:01:02 GMT</d:getlastmodified><d:resourcetype/></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
 </d:response>
 <d:response>
  <d:href>https://cloud.example.com/remote.php/dav/files/alice/Joplin%20Notes/info.json</d:href>
  <d:propstat><d:prop><d:getetag>"etag-info"</d:getetag><d:getlastmodified>Wed, 17 Dec 2026 09:00:00 GMT</d:getlastmodified><d:resourcetype/></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
 </d:response>
 <d:response>
  <d:href>/remote.php/dav/files/alice/Joplin%20Notes/.resource/</d:href>
  <d:propstat><d:prop><d:getlastmodified>Wed, 17 Dec 2026 09:00:00 GMT</d:getlastmodified><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
 </d:response>
 <d:response>
  <d:href>/remote.php/dav/files/alice/Joplin%20Notes/b0000000000000000000000000000002.md</d:href>
  <d:propstat><d:prop><d:getlastmodified>Wed, 17 Dec 2026 10:05:00 GMT</d:getlastmodified><d:resourcetype/></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
 </d:response>
</d:multistatus>
XML;

	public function testListingHasFilesOnly(): void {
		$files = WebDavClient::parseListing(self::LISTING, '/remote.php/dav/files/alice/Joplin%20Notes');
		$this->assertSame(['a0000000000000000000000000000001.md', 'info.json', 'b0000000000000000000000000000002.md'], array_keys($files));
		$this->assertSame('etag-1', $files['a0000000000000000000000000000001.md']['etag']);
		$this->assertSame(strtotime('2026-12-17 10:01:02 UTC'), $files['a0000000000000000000000000000001.md']['modified']);
	}

	public function testFallsBackToModificationTimeWithoutEtag(): void {
		$files = WebDavClient::parseListing(self::LISTING, '/remote.php/dav/files/alice/Joplin Notes');
		$this->assertSame((string)strtotime('2026-12-17 10:05:00 UTC'), $files['b0000000000000000000000000000002.md']['etag']);
	}

	public function testRejectsInvalidXml(): void {
		$this->expectException(JoplinServerException::class);
		WebDavClient::parseListing('<html>Login</html', '/x');
	}

	public function testIgnoresExternalEntities(): void {
		$xml = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
			. '<d:multistatus xmlns:d="DAV:"><d:response><d:href>/f/&x;.md</d:href><d:propstat><d:prop><d:getetag>"e"</d:getetag><d:resourcetype/></d:prop></d:propstat></d:response></d:multistatus>';
		$files = WebDavClient::parseListing($xml, '/f');
		foreach (array_keys($files) as $name) {
			$this->assertStringNotContainsString('root:', $name);
		}
	}
}
