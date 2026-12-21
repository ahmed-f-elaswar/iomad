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
require_once($CFG->dirroot . '/auth/iomadoidc/lib.php');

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
            iomadoidcclient::pkce_challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk')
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

    /**
     * Configure a client secret and endpoints and return the authorization code flow using a mock provider.
     *
     * @param \auth_iomadoidc\tests\mockhttpclient $httpclient
     * @return \auth_iomadoidc\loginflow\authcode
     */
    private function authcode_flow(\auth_iomadoidc\tests\mockhttpclient $httpclient): \auth_iomadoidc\loginflow\authcode {
        foreach ([
            'idptype' => AUTH_IOMADOIDC_IDP_TYPE_OTHER,
            'clientauthmethod' => AUTH_IOMADOIDC_AUTH_METHOD_SECRET,
            'clientid' => 'id',
            'clientsecret' => 'secret',
            'authendpoint' => 'https://example.com/authorize',
            'tokenendpoint' => 'https://example.com/token',
        ] as $name => $value) {
            set_config($name, $value, 'auth_iomadoidc');
        }
        $flow = new \auth_iomadoidc\loginflow\authcode();
        $flow->set_httpclient($httpclient);
        return $flow;
    }

    /**
     * Store a new authorization request state as the sign-in redirect does.
     *
     * @return \stdClass The stored state record, including its PKCE verifier.
     */
    private function new_authorization_state(): \stdClass {
        global $DB;
        $client = new \auth_iomadoidc\tests\mockiomadoidcclient(new \auth_iomadoidc\tests\mockhttpclient());
        $client->setcreds('id', 'secret', 'https://example.com/redirect', 'resource', 'openid');
        $params = $client->getauthrequestparams();
        return $DB->get_record('auth_iomadoidc_state', ['state' => $params['state']], '*', MUST_EXIST);
    }

    /**
     * Deliver a provider callback to the redirect handler and return the error code it stops with.
     *
     * @param \auth_iomadoidc\loginflow\authcode $flow
     * @param string $state
     * @return string
     */
    private function callback_error(\auth_iomadoidc\loginflow\authcode $flow, string $state): string {
        $_GET = ['state' => $state, 'code' => 'authcode'];
        try {
            $flow->handleredirect();
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        } finally {
            $_GET = [];
        }
        $this->fail('The callback must stop with an error in this test.');
    }

    /**
     * A callback consumes its state before the token request, so the state cannot be used again.
     *
     * @covers \auth_iomadoidc\loginflow\authcode::handleredirect
     */
    public function test_callback_state_is_single_use(): void {
        global $DB;
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $flow = $this->authcode_flow($httpclient);
        $staterec = $this->new_authorization_state();
        $httpclient->set_response(json_encode(['error' => 'invalid_grant', 'error_description' => 'Refused by the test.']));

        $this->assertSame('erroriomadoidccall_message', $this->callback_error($flow, $staterec->state));
        parse_str($httpclient->lastpostfields, $sent);
        $this->assertSame($staterec->codeverifier, $sent['code_verifier']);
        $this->assertFalse($DB->record_exists('auth_iomadoidc_state', ['id' => $staterec->id]));

        $httpclient->lastpostfields = null;
        $this->assertSame('errorauthunknownstate', $this->callback_error($flow, $staterec->state));
        $this->assertNull($httpclient->lastpostfields);
    }

    /**
     * A state stored without a PKCE verifier is refused and consumed without a token request.
     *
     * @covers \auth_iomadoidc\loginflow\authcode::handleredirect
     */
    public function test_callback_refuses_and_consumes_state_without_verifier(): void {
        global $DB;
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $flow = $this->authcode_flow($httpclient);
        $staterec = $this->new_authorization_state();
        $DB->set_field('auth_iomadoidc_state', 'codeverifier', null, ['id' => $staterec->id]);

        $this->assertSame('errorauthpkcemissing', $this->callback_error($flow, $staterec->state));
        $this->assertFalse($DB->record_exists('auth_iomadoidc_state', ['id' => $staterec->id]));
        $this->assertSame('errorauthunknownstate', $this->callback_error($flow, $staterec->state));
        $this->assertNull($httpclient->lastpostfields);
    }

    /**
     * The scheduled cleanup removes states older than five minutes, so their callbacks are refused.
     *
     * @covers \auth_iomadoidc\task\cleanup_iomadoidc_state_and_token::execute
     */
    public function test_cleanup_expires_states_older_than_five_minutes(): void {
        global $DB;
        $httpclient = new \auth_iomadoidc\tests\mockhttpclient();
        $flow = $this->authcode_flow($httpclient);
        $expired = $this->new_authorization_state();
        $current = $this->new_authorization_state();
        // Clear margins on both sides of the cutoff, which the task computes when it runs.
        $DB->set_field('auth_iomadoidc_state', 'timecreated', time() - 10 * MINSECS, ['id' => $expired->id]);
        $DB->set_field('auth_iomadoidc_state', 'timecreated', time() - MINSECS, ['id' => $current->id]);

        (new \auth_iomadoidc\task\cleanup_iomadoidc_state_and_token())->execute();

        $this->assertFalse($DB->record_exists('auth_iomadoidc_state', ['id' => $expired->id]));
        $this->assertTrue($DB->record_exists('auth_iomadoidc_state', ['id' => $current->id]));
        $this->assertSame('errorauthunknownstate', $this->callback_error($flow, $expired->state));
        $this->assertNull($httpclient->lastpostfields);

        $httpclient->set_response(json_encode(['error' => 'invalid_grant', 'error_description' => 'Refused by the test.']));
        $this->assertSame('erroriomadoidccall_message', $this->callback_error($flow, $current->state));
        parse_str($httpclient->lastpostfields, $sent);
        $this->assertSame($current->codeverifier, $sent['code_verifier']);
    }
}