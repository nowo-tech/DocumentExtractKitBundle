<?php

declare(strict_types=1);

namespace App\Controller;

use App\Form\LoginType;
use LogicException;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\UiKitBundle\View\AuthPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Demo pages: the home (engines of the bundle, sample documents, console commands) and the form login. The review
 * pages themselves are the bundle's (`ui.enabled`, mounted at /documents).
 */
final class DemoController extends AbstractController
{
    /** Sample documents in public/samples (copies of the bundle's test fixtures). */
    private const SAMPLES = [
        ['file' => 'norma43.txt', 'format' => 'Norma 43 (AEB / CSB 43) bank statement', 'type' => 'bank_statement'],
        ['file' => 'camt053.xml', 'format' => 'ISO 20022 CAMT.053 bank statement (one broken entry: shows an issue)', 'type' => 'bank_statement'],
        ['file' => 'statement.ofx', 'format' => 'OFX bank statement', 'type' => 'bank_statement'],
    ];

    /**
     * Builds the controller.
     */
    public function __construct(private readonly EngineRegistry $engines)
    {
    }

    #[Route('/', name: 'demo_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        $tenant  = new TenantId('default');
        $engines = [];
        foreach ($this->engines->all() as $engine) {
            $engines[] = [
                'name'      => $engine->name(),
                'kind'      => $engine->kind()->value,
                'available' => $engine->isAvailable($tenant),
            ];
        }

        return $this->render('demo/home.html.twig', [
            'engines'  => $engines,
            'samples'  => self::SAMPLES,
            'worker'   => $request->server->has('FRANKENPHP_WORKER'),
            'commands' => [
                'bin/console nowo:document-extract:engines',
                'bin/console nowo:document-extract:intake public/samples/norma43.txt --type=bank_statement --actor=admin',
                'bin/console nowo:document-extract:export bank_statement json',
                'bin/console nowo:document-extract:maintain',
                'bin/console nowo:document-extract:settings',
            ],
        ]);
    }

    #[Route('/login', name: 'demo_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        $form  = $this->createForm(LoginType::class, null, [
            'action'        => $this->generateUrl('demo_login'),
            'last_username' => $auth->getLastUsername(),
            'target_path'   => $this->generateUrl('demo_home'),
        ]);
        $error = $auth->getLastAuthenticationError();

        return $this->render('@NowoUiKit/page/auth.html.twig', ['page' => new AuthPage(
            'Sign in',
            $form->createView(),
            'Demo users: admin (ROLE_ADMIN: uploads, reviews, approves and exports) and clerk (ROLE_CLERK: uploads and views only). Password "demo".',
            'Document Extract Kit demo',
            $error !== null ? 'The username or password is incorrect.' : null,
            'Sign in',
            formAttributes: ['data-turbo' => 'false', 'data-testid' => 'login-form'],
            documentTitle: 'Sign in',
        )], new Response(status: $error !== null ? 401 : 200));
    }

    #[Route('/logout', name: 'demo_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new LogicException('Handled by the firewall.');
    }
}
