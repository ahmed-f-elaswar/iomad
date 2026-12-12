<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * IOMADOIDC client test cases.
 *
 * @package auth_iomadoidc
 * @author James McQuillan <james.mcquillan@remote-learner.net>
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @copyright (C) 2014 onwards Microsoft, Inc. (http://microsoft.com/)
 */



namespace auth_iomadoidc;

defined('MOODLE_INTERNAL') || die();

global $CFG;

/**
 * Tests iomadoidcclient.
 *
 * @group auth_iomadoidc
 * @group office365
 */
final class iomadoidcclient_test extends \advanced_testcase {
    /**
     * Perform setup before every test. This tells Moodle's phpunit to reset the database after every test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
    }

    /**
     * Test getting and setting credentials.
     *
     * @covers \auth_iomadoidc\tests\mockiomadoidcclient::setcreds
     */
    public function test_creds_getters_and_setters(): void {
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $client = new \auth_iomadoidc\tests\mockiomadoidcclient($httpclient);

        $this->assertNull($client->get_clientid());
        $this->assertNull($client->get_clientsecret());
        $this->assertNull($client->get_redirecturi());

        $id = 'id';
        $secret = 'secret';
        $redirecturi = 'redirecturi';
        $tokenresource = 'resource';
        $scope = (isset($this->config->iomadoidcscope)) ? $this->config->iomadoidcscope : null;
        $client->setcreds($id, $secret, $redirecturi, $tokenresource, $scope);

        $this->assertEquals($id, $client->get_clientid());
        $this->assertEquals($secret, $client->get_clientsecret());
        $this->assertEquals($redirecturi, $client->get_redirecturi());
        $this->assertEquals($tokenresource, $client->get_tokenresource());
    }

    /**
     * Dataprovider returning endpoints.
     *
     * @return array Array of arrays of test parameters.
     */
    public static function dataprovider_endpoints(): array {
        $tests = [];

        $tests['oneinvalid'] = [
                ['auth' => 100],
                ['Exception', 'Invalid Endpoint URI received.'],
        ];

        $tests['oneinvalidonevalid1'] = [
                ['auth' => 100, 'token' => 'http://example.com/token'],
                ['Exception', 'Invalid Endpoint URI received.'],
        ];

        $tests['oneinvalidonevalid2'] = [
                ['token' => 'http://example.com/token', 'auth' => 100],
                ['Exception', 'Invalid Endpoint URI received.'],
        ];

        $tests['onevalid'] = [
                ['token' => 'http://example.com/token'],
                [],
        ];

        $tests['twovalid'] = [
                ['auth' => 'http://example.com/auth', 'token' => 'http://example.com/token'],
                [],
        ];

        return $tests;
    }

    /**
     * Test setting and getting endpoints.
     *
     * @dataProvider dataprovider_endpoints
     * @covers \auth_iomadoidc\tests\mockiomadoidcclient::setendpoints
     * @param array $endpoints
     * @param array $expectedexception
     */
    public function test_endpoints_getters_and_setters(array $endpoints, array $expectedexception): void {
        if (!empty($expectedexception)) {
            $this->expectException($expectedexception[0]);
            $this->expectExceptionMessage($expectedexception[1]);
        }
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $client = new \auth_iomadoidc\tests\mockiomadoidcclient($httpclient);
        $client->setendpoints($endpoints);

        foreach ($endpoints as $type => $uri) {
            $this->assertEquals($uri, $client->get_endpoint($type));
        }
    }

    /**
     * Authorization requests carry an S256 challenge derived from the verifier stored with the state.
     *
     * @covers \auth_iomadoidc\iomadoidcclient::getauthrequestparams
     */
    public function test_authrequest_params_include_s256_pkce_challenge(): void {
        global $DB;
        $client = new \auth_iomadoidc\tests\mockiomadoidcclient(new \auth_iomadoidc\tests\mockhttpclient());
        $client->setcreds('id', 'secret', 'https://example.com/redirect', 'resource', 'openid');

        $params = $client->getauthrequestparams();

        $this->assertSame('S256', $params['code_challenge_method']);
        $staterec = $DB->get_record('auth_iomadoidc_state', ['state' => $params['state']], '*', MUST_EXIST);
        $this->assertTrue(iomadoidcclient::is_valid_pkce_verifier($staterec->codeverifier));
        $this->assertSame(iomadoidcclient::pkce_challenge($staterec->codeverifier), $params['code_challenge']);
        $this->assertStringNotContainsString($staterec->codeverifier, http_build_query($params));

        $other = $client->getauthrequestparams();
        $this->assertNotSame($params['code_challenge'], $other['code_challenge']);
    }

    /**
     * The RFC 7636 appendix B example verifier yields the documented challenge.
     *
     * @covers \auth_iomadoidc\iomadoidcclient::pkce_challenge
     */
    public function test_pkce_challenge_matches_rfc7636_example(): void {
        $this->assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            iomadoidcclient::pkce_challenge('dBjftJeZ4CVP-mJ0kz23hRNiZnFJVM2cWE4yhs1KvJw')
        );
    }

    /**
     * Token requests send the verifier and refuse to run without a valid one.
     *
     * @covers \auth_iomadoidc\iomadoidcclient::tokenrequest
     */
    public function test_tokenrequest_sends_verifier_and_rejects_missing_verifier(): void {
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $client = new \auth_iomadoidc\tests\mockiomadoidcclient($httpclient);
        $client->setcreds('id', 'secret', 'https://example.com/redirect', 'resource', 'openid');
        $client->setendpoints(['token' => 'https://example.com/token']);
        $httpclient->set_response(json_encode(['id_token' => 'idtoken', 'access_token' => 'token']));
        $verifier = iomadoidcclient::generate_pkce_verifier();

        $client->tokenrequest('authcode', $verifier);
        parse_str($httpclient->lastpostfields, $sent);
        $this->assertSame($verifier, $sent['code_verifier']);
        $this->assertSame('authcode', $sent['code']);

        $httpclient->lastpostfields = null;
        try {
            $client->tokenrequest('authcode', 'short');
            $this->fail('A token request without a valid PKCE verifier must fail.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorauthpkcemissing', $e->errorcode);
        }
        $this->assertNull($httpclient->lastpostfields);
    }
}