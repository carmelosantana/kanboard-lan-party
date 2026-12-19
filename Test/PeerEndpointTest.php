<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/EndpointHarness.php';

use Kanboard\Plugin\LanParty\Controller\LanPartyPeerController;
use Kanboard\Plugin\LanParty\Plugin;
use Kanboard\Core\Security\Role;
use KanboardTests\units\Base;

final class PeerEndpointTest extends Base
{
    use EndpointHarness;

    public function testTemporaryScoreRateLimitCanRetry(): void
    {
        $this->assertSame(429,\Kanboard\Plugin\LanParty\Model\PeerDispatcher::status(['error'=>'rate_limited']));
        $this->assertSame(400,\Kanboard\Plugin\LanParty\Model\PeerDispatcher::status(['error'=>'bad_request']));
        $this->assertSame(200,\Kanboard\Plugin\LanParty\Model\PeerDispatcher::status(['ok'=>true]));
    }

    public function testOnlyExchangeIsPublicAndSessionHeadersCannotReplaceTls(): void
    {
        (new Plugin($this->container))->initialize();
        $access = $this->container['applicationAccessMap'];
        $this->assertContains(Role::APP_PUBLIC, $access->getRoles('LanPartyPeerController', 'exchange'));
        $this->assertNotContains(Role::APP_PUBLIC, $access->getRoles('LanPartyPeerController', 'index'));
        $this->get([]);
        (new LanPartyPeerController($this->container))->exchange();
        $this->assertSame(405, $this->captured['status']);

        $this->request(['REQUEST_METHOD'=>'POST', 'HTTP_LANPARTY_TLS_PEER'=>'https://a.example',
            'HTTP_LANPARTY_TLS_VERIFY'=>'SUCCESS'], [], []);
        (new LanPartyPeerController($this->container))->exchange();
        $this->assertSame(403, $this->captured['status']);
    }

    public function testDeclaredOversizedEnvelopeIsRejectedBeforeReadingBody(): void
    {
        (new Plugin($this->container))->initialize();
        $this->request(['REQUEST_METHOD'=>'POST', 'LANPARTY_TLS_PEER'=>'https://a.example',
            'LANPARTY_TLS_VERIFY'=>'SUCCESS', 'CONTENT_LENGTH'=>'524289'], [], []);
        (new LanPartyPeerController($this->container))->exchange();
        $this->assertSame(413, $this->captured['status']);
    }
}
