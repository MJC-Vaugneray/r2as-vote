<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\MailerInterface;

final class VoteFlowTest extends WebTestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const VOTER = '22222222-2222-4222-8222-222222222222';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertStringEndsWith('_test', (string) $this->db->getDatabase());
        $this->db->executeStatement('TRUNCATE response_type1, proposal, users, events');
        foreach (['events', 'proposal', 'users', 'response_type1'] as $table) {
            $this->db->executeStatement("ALTER SEQUENCE {$table}_id_seq RESTART WITH 1000");
        }
        $this->db->insert('events', ['id' => 1, 'name' => 'AG 2026', 'uuid' => self::ADMIN, 'mail' => 'admin@example.org', 'state' => 'true', 'created_at' => '2026-01-01']);
        $this->db->insert('proposal', ['id' => 1, 'event_id_id' => 1, 'type' => 1, 'name' => 'Budget']);
        $this->db->insert('proposal', ['id' => 2, 'event_id_id' => 1, 'type' => 1, 'name' => 'Statuts']);
        $this->db->insert('users', ['id' => 1, 'event_id_id' => 1, 'mail' => 'alice@example.org', 'name' => 'Alice', 'factor' => 3, 'uuid' => self::VOTER]);
    }

    private function votes(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM response_type1');
    }

    public function testCreateEventSendsAdminLink(): void
    {
        $this->client->request('GET', '/new-vote');
        $this->client->submitForm('Créer le vote', ['form[name]' => 'Nouveau', 'form[mail]' => 'new@example.org']);
        self::assertEmailCount(1);
        self::assertResponseRedirects();
        $uuid = $this->db->fetchOne("SELECT uuid FROM events WHERE name = 'Nouveau'");
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), 'https://vote.r2as.org/param-vote/' . $uuid);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testInvalidInputIsAFormErrorNotACrash(): void
    {
        foreach ([
            ['/new-vote', 'Créer le vote', ['form[name]' => '', 'form[mail]' => 'a@example.org']],
            ['/new-vote', 'Créer le vote', ['form[name]' => str_repeat('a', 256), 'form[mail]' => 'a@example.org']],
            ['/new-vote', 'Créer le vote', ['form[name]' => 'x', 'form[mail]' => 'pas un mail']],
            ['/new-vote', 'Créer le vote', ['form[name]' => 'x', 'form[mail]' => 'a@example.org', 'form[description]' => str_repeat('a', 1025)]],
            ['/param-proposals/' . self::ADMIN, 'Ajouter la proposition', ['form[name]' => '']],
            ['/param-proposals/' . self::ADMIN, 'Ajouter la proposition', ['form[name]' => str_repeat('a', 513)]],
            ['/param-users/' . self::ADMIN, 'Ajouter le votant', ['form[name]' => '', 'form[mail]' => 'a@example.org']],
        ] as $i => [$url, $button, $data]) {
            $this->client->request('GET', $url);
            $this->client->submitForm($button, $data);
            self::assertSame(422, $this->client->getResponse()->getStatusCode(), "case $i");
        }
    }

    public function testVoteIsWeightedAndFinal(): void
    {
        $page = $this->client->request('GET', '/vote/' . self::VOTER);
        $for = $page->selectButton('Pour')->form();
        $against = $page->selectButton('Contre')->form();
        $this->client->submit($for);
        self::assertResponseRedirects('/vote/' . self::VOTER . '#proposition-1');
        $this->client->submit($against);
        self::assertSame(1, $this->votes());
        self::assertSame(3, $this->db->fetchOne('SELECT positive FROM response_type1'));

        $this->client->request('GET', '/results/' . self::ADMIN);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Alice');
    }

    public function testVotingOnTwoProposalsInARowWorks(): void
    {
        $page = $this->client->request('GET', '/vote/' . self::VOTER);
        $this->client->submit($page->selectButton('Pour')->eq(0)->form());
        $this->client->submit($page->selectButton('Pour')->eq(1)->form());
        self::assertSame(2, $this->votes());
    }

    public function testCannotVoteOnceClosedEvenWithAnAlreadyOpenPage(): void
    {
        $page = $this->client->request('GET', '/vote/' . self::VOTER);
        $this->db->executeStatement('UPDATE events SET state = false');
        $this->client->submit($page->selectButton('Pour')->form());
        self::assertSame(0, $this->votes());
    }

    public function testDatabaseRefusesASecondVote(): void
    {
        $vote = ['event_id_id' => 1, 'user_id_id' => 1, 'proposal_id_id' => 1, 'positive' => 3];
        $this->db->insert('response_type1', ['id' => 1] + $vote);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->insert('response_type1', ['id' => 2] + $vote);
    }

    public function testVoteWithoutCsrfTokenIsRefused(): void
    {
        $this->client->request('POST', '/vote/' . self::VOTER . '/1/1/positive');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->votes());
        $this->client->request('POST', '/disable/' . self::ADMIN);
        self::assertTrue($this->db->fetchOne('SELECT state FROM events'));
    }

    public function testMailFailureDoesNotCrashAfterSaving(): void
    {
        self::getContainer()->set(MailerInterface::class, new class implements MailerInterface {
            public function send(\Symfony\Component\Mime\RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new \RuntimeException('smtp down');
            }
        });
        $this->client->request('GET', '/param-users/' . self::ADMIN);
        $this->client->submitForm('Ajouter le votant', ['form[name]' => 'Bob', 'form[mail]' => 'bob@example.org', 'form[factor]' => '1']);
        self::assertResponseRedirects();
        self::assertSame(2, $this->db->fetchOne('SELECT COUNT(*) FROM users'));
    }

    public function testCsvImport(): void
    {
        $import = function (string $csv): void {
            $this->client->request('GET', '/param-users-batch/' . self::ADMIN);
            $this->client->submitForm('Importer les votants', ['form[csv]' => $csv]);
        };
        $count = fn (): int => $this->db->fetchOne('SELECT COUNT(*) FROM users');

        $import("Bob,bob@example.org,2\nEve,pas-un-mail,1");
        self::assertSame(1, $count(), 'one invalid row cancels the import');
        self::assertSelectorTextContains('main', 'Ligne 2, email');
        $import("Bob,bob@example.org,11");
        self::assertSame(1, $count(), 'factor out of range');
        $import(str_repeat('é', 256) . ',long@example.org,1');
        self::assertSame(1, $count(), 'name too long');

        // Header row and semicolons: what a French Excel produces.
        $import("nom;mail;nombreDeVoix\nBob;bob@example.org;2\nEve;eve@example.org;");
        self::assertSame(3, $count());
        self::assertSame(2, $this->db->fetchOne("SELECT factor FROM users WHERE name = 'Bob'"));
        self::assertSame(1, $this->db->fetchOne("SELECT factor FROM users WHERE name = 'Eve'"));

        $import("bob,BOB@example.org,2");
        self::assertSame(3, $count(), 'importing the same person again gives no second vote');
    }

    public function testDeleteVoterRemovesVotesOnlyInsideItsEvent(): void
    {
        $page = $this->client->request('GET', '/vote/' . self::VOTER);
        $this->client->submit($page->selectButton('Pour')->form());
        $this->db->insert('events', ['id' => 2, 'name' => 'Autre', 'uuid' => 'autre', 'mail' => 'x@example.org', 'state' => 'true', 'created_at' => '2026-01-01']);

        $form = $this->client->request('GET', '/list-users/' . self::ADMIN)->selectButton('Supprimer')->form();
        $token = $form->get('_token')->getValue();
        $this->client->request('POST', '/delete-user/autre/1', ['_token' => $token]);
        self::assertSame(1, $this->votes());

        $this->client->submit($form);
        self::assertResponseRedirects('/list-users/' . self::ADMIN);
        self::assertSame(0, $this->votes());
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM users'));
    }

    public function testPagesRender(): void
    {
        foreach (['/', '/new-vote', '/param-vote/', '/param-proposals/', '/param-users/', '/param-users-batch/', '/list-users/', '/results/'] as $path) {
            $this->client->request('GET', substr_count($path, '/') > 1 ? $path . self::ADMIN : $path);
            self::assertResponseIsSuccessful($path);
        }
        $this->client->request('GET', '/param-vote/inconnu');
        self::assertResponseStatusCodeSame(404);
    }

    public function testResendInvitation(): void
    {
        $this->client->request('GET', '/list-users/' . self::ADMIN);
        $this->client->submitForm('Renvoyer');
        self::assertEmailCount(1);
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), 'https://vote.r2as.org/vote/' . self::VOTER);
        self::assertResponseRedirects('/list-users/' . self::ADMIN);
    }

    public function testCannotVoteOnAnotherEventsProposal(): void
    {
        $this->db->insert('events', ['id' => 2, 'name' => 'Autre', 'uuid' => 'autre', 'mail' => 'x@example.org', 'state' => 'true', 'created_at' => '2026-01-01']);
        $form = $this->client->request('GET', '/vote/' . self::VOTER)->selectButton('Pour')->form();
        $this->db->executeStatement('UPDATE proposal SET event_id_id = 2 WHERE id = 1');
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->votes());
    }

    public function testResultsShowWeightedTally(): void
    {
        $this->db->insert('users', ['id' => 2, 'event_id_id' => 1, 'mail' => 'bob@example.org', 'name' => 'Bob', 'factor' => 1, 'uuid' => 'bob']);
        $this->db->insert('response_type1', ['id' => 1, 'event_id_id' => 1, 'user_id_id' => 1, 'proposal_id_id' => 1, 'positive' => 3]);
        $this->db->insert('response_type1', ['id' => 2, 'event_id_id' => 1, 'user_id_id' => 2, 'proposal_id_id' => 1, 'negative' => 1]);
        $this->client->request('GET', '/results/' . self::ADMIN);
        self::assertAnySelectorTextContains('main', '75 %');
        self::assertAnySelectorTextContains('main', '25 %');
        self::assertAnySelectorTextContains('main', '2 votants');
    }
}
