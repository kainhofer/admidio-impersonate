<?php
/**
 * The impersonation button on the profile page, against a real database.
 *
 * Whether the button is there depends on the memberships of the administrator and of the user of the
 * profile, which is why it is tested with the database and not with mocks.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Impersonate\Tests\Integration;

require_once dirname(__DIR__) . '/autoload.php';

use Admidio\Tests\Support\AdministratorTestCase;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\UI\Presenter\PagePresenter;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Impersonate\Impersonate;
use AdmidioPlugin\Impersonate\Service\ImpersonationService;

final class ImpersonationProfileActionTest extends AdministratorTestCase
{
    private AdmidioTestFixture $fixture;

    /**
     * Start every test without an impersonation and without a profile in the request.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = new AdmidioTestFixture($this->getDatabase());
        ImpersonationService::resetCache();
        unset($_SESSION[ImpersonationService::SESSION_KEY], $_GET['user_uuid']);
    }

    /**
     * Leave neither an impersonation nor a profile in the request behind for the next test.
     * @return void
     */
    protected function tearDown(): void
    {
        unset($_SESSION[ImpersonationService::SESSION_KEY], $_GET['user_uuid']);
        ImpersonationService::resetCache();

        parent::tearDown();
    }

    /**
     * A page that only records what is added to it, so that no theme and no Smarty is needed.
     * @param string $htmlId The HTML ID the page reports, i.e. which page it pretends to be.
     * @return PagePresenter
     */
    private function page(string $htmlId): PagePresenter
    {
        return new class ($htmlId) extends PagePresenter {
            /** @var array<int,array{id: string, name: string, url: string, icon: string}> */
            public array $items = array();
            public string $javascript = '';

            /**
             * Remember the HTML ID without building the template engine of a real page.
             * @param string $htmlId The HTML ID the page reports.
             */
            public function __construct(string $htmlId)
            {
                $this->id = $htmlId;
            }

            /**
             * Record a function of the page instead of adding it to the menu.
             * @param string $id The HTML ID of the button.
             * @param string $name The label of the button.
             * @param string $url The link of the button.
             * @param string $icon The icon class of the button.
             * @param string $parentMenuItemId Not used here.
             * @param int $badgeCount Not used here.
             * @param string $description Not used here.
             * @return void
             */
            public function addPageFunctionsMenuItem(string $id, string $name, string $url, string $icon, string $parentMenuItemId = '', int $badgeCount = 0, string $description = ''): void
            {
                $this->items[] = array('id' => $id, 'name' => $name, 'url' => $url, 'icon' => $icon);
            }

            /**
             * Record the JavaScript instead of adding it to the page.
             * @param string $javascriptCode The JavaScript code.
             * @param bool $executeAfterPageLoad Not used here.
             * @return void
             */
            public function addJavascript(string $javascriptCode, bool $executeAfterPageLoad = false): void
            {
                $this->javascript .= $javascriptCode;
            }
        };
    }

    /**
     * Create a user who is a member of a role of the current organization.
     * @return User
     */
    private function createMemberOfThisOrganization(): User
    {
        $login = 'imp_' . bin2hex(random_bytes(4));
        $userId = (int)$this->fixture->createAndSaveUser($login, $login . '@example.org')['usr_id'];
        $roleId = (int)$this->fixture->createAndSaveRole('Impersonate ' . $userId, (int)$GLOBALS['gCurrentOrgId'])['rol_id'];
        $this->fixture->assignUserToRole($userId, $roleId);

        return new User($this->getDatabase(), $GLOBALS['gProfileFields'], $userId);
    }

    public function testTheProfileOfAMemberGetsTheButton(): void
    {
        $target = $this->createMemberOfThisOrganization();
        $_GET['user_uuid'] = (string)$target->getValue('usr_uuid');
        $page = $this->page('adm_profile');

        // The tests run without a session, the button only needs its CSRF token.
        $session = $GLOBALS['gCurrentSession'] ?? null;
        $GLOBALS['gCurrentSession'] = new class {
            /**
             * The CSRF token the button sends along.
             * @return string
             */
            public function getCsrfToken(): string
            {
                return 'test-csrf-token';
            }
        };
        try {
            Impersonate::addProfileAction($page);
        } finally {
            $GLOBALS['gCurrentSession'] = $session;
        }

        $this->assertCount(1, $page->items);
        $this->assertSame('menu_item_impersonate_start', $page->items[0]['id']);
        $this->assertSame('bi-incognito', $page->items[0]['icon']);
        $this->assertStringContainsString('#menu_item_impersonate_start', $page->javascript);
        $this->assertStringContainsString('admidio-messagebox', $page->javascript);
        $this->assertStringContainsString('start.php', $page->javascript);
        $this->assertStringContainsString((string)$target->getValue('usr_uuid'), $page->javascript);
        $this->assertStringContainsString('test-csrf-token', $page->javascript);
    }

    public function testOtherPagesGetNoButton(): void
    {
        $_GET['user_uuid'] = (string)$this->createMemberOfThisOrganization()->getValue('usr_uuid');
        $page = $this->page('adm_contacts');

        Impersonate::addProfileAction($page);

        $this->assertSame(array(), $page->items);
        $this->assertSame('', $page->javascript);
    }

    public function testTheOwnProfileGetsNoButton(): void
    {
        $page = $this->page('adm_profile');

        Impersonate::addProfileAction($page);

        $this->assertSame(array(), $page->items);

        $_GET['user_uuid'] = (string)$GLOBALS['gCurrentUser']->getValue('usr_uuid');
        Impersonate::addProfileAction($page);

        $this->assertSame(array(), $page->items);
    }

    public function testAUserWhoIsNoMemberOfThisOrganizationGetsNoButton(): void
    {
        $login = 'imp_' . bin2hex(random_bytes(4));
        $userId = (int)$this->fixture->createAndSaveUser($login, $login . '@example.org')['usr_id'];
        $target = new User($this->getDatabase(), $GLOBALS['gProfileFields'], $userId);
        $_GET['user_uuid'] = (string)$target->getValue('usr_uuid');
        $page = $this->page('adm_profile');

        Impersonate::addProfileAction($page);

        $this->assertSame(array(), $page->items);
    }

    public function testThereIsNoButtonDuringAnImpersonation(): void
    {
        $_GET['user_uuid'] = (string)$this->createMemberOfThisOrganization()->getValue('usr_uuid');
        $_SESSION[ImpersonationService::SESSION_KEY] = array('admin_id' => 1, 'target_id' => 2, 'begin' => time());
        $page = $this->page('adm_profile');

        Impersonate::addProfileAction($page);

        $this->assertSame(array(), $page->items);
    }
}
