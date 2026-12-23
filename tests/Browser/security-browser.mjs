import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const root = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../..',
);
const php = process.env.PHP_BINARY || 'php';

function findBrowser() {
    const candidates = [];

    if (process.env.PLAYWRIGHT_BROWSER_PATH) {
        candidates.push(process.env.PLAYWRIGHT_BROWSER_PATH);
    }

    const cache = path.join(os.homedir(), '.cache', 'ms-playwright');

    if (fs.existsSync(cache)) {
        for (const entry of fs.readdirSync(cache)) {
            if (entry.startsWith('chromium_headless_shell-')) {
                candidates.push(
                    path.join(
                        cache,
                        entry,
                        'chrome-headless-shell-linux64',
                        'chrome-headless-shell',
                    ),
                );
            }

            if (entry.startsWith('chromium-')) {
                candidates.push(
                    path.join(cache, entry, 'chrome-linux', 'chrome'),
                );
            }
        }
    }

    candidates.push(
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
    );

    const found = candidates.find((candidate) => fs.existsSync(candidate));

    if (!found) {
        throw new Error(
            'No Chromium/Chrome executable found. Set PLAYWRIGHT_BROWSER_PATH.',
        );
    }

    return found;
}

function freePort() {
    return new Promise((resolve, reject) => {
        const server = net.createServer();
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const { port } = server.address();
            server.close(() => resolve(port));
        });
    });
}

function run(command, args, env) {
    const result = spawnSync(command, args, {
        cwd: root,
        env,
        encoding: 'utf8',
    });

    if (result.status !== 0) {
        throw new Error(
            `${command} ${args.join(' ')} failed:\n${result.stdout}\n${result.stderr}`,
        );
    }

    return result.stdout;
}

async function waitForServer(url, timeoutMs = 20000) {
    const deadline = Date.now() + timeoutMs;

    while (Date.now() < deadline) {
        try {
            const response = await fetch(`${url}/up`);

            if (response.ok) {
                return;
            }
        } catch {
            // Server is still starting.
        }

        await new Promise((resolve) => setTimeout(resolve, 250));
    }

    throw new Error(`Server did not become ready at ${url}`);
}

function assert(condition, message) {
    if (!condition) {
        throw new Error(`Assertion failed: ${message}`);
    }
}

const tempDirectory = fs.mkdtempSync(
    path.join(os.tmpdir(), 'portolio-browser-'),
);
const database = path.join(tempDirectory, 'database.sqlite');
fs.writeFileSync(database, '');

const port = await freePort();
const baseUrl = `http://127.0.0.1:${port}`;
const env = {
    ...process.env,
    APP_ENV: 'testing',
    APP_DEBUG: 'false',
    APP_URL: baseUrl,
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: database,
    SESSION_DRIVER: 'database',
    CACHE_STORE: 'array',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    CSP_MODE: process.env.CSP_MODE || 'report-only',
};

let serverProcess;
let browser;

try {
    run('npm', ['run', 'build'], env);
    run(php, ['artisan', 'migrate', '--force'], env);

    const seedScript = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

        $content = config('portfolio.defaults');
        $content['profile']['name'] = 'Xuan <script>window.__xss=1</script>';
        $content['profile']['tagline'] = '<img src=x onerror="window.__xss=2">';
        App\\Models\\PortfolioSetting::updateContent($content);

        $user = App\\Models\\User::create([
            'name' => 'Browser Test',
            'email' => 'browser@example.com',
            'password' => 'Password123!',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
    `;

    run(php, ['-r', seedScript], env);

    serverProcess = spawn(
        php,
        [
            'artisan',
            'serve',
            '--host=127.0.0.1',
            `--port=${port}`,
            '--no-reload',
        ],
        {
            cwd: root,
            env,
            stdio: ['ignore', 'pipe', 'pipe'],
            detached: true,
        },
    );

    await waitForServer(baseUrl);

    browser = await chromium.launch({
        executablePath: findBrowser(),
        headless: true,
        args: ['--no-sandbox'],
    });

    const context = await browser.newContext();
    const page = await context.newPage();
    const dialogs = [];
    const pageErrors = [];
    page.on('dialog', async (dialog) => {
        dialogs.push(dialog.message());
        await dialog.dismiss();
    });
    page.on('pageerror', (error) => pageErrors.push(error.message));

    const response = await page.goto(`${baseUrl}/`, {
        waitUntil: 'networkidle',
    });

    assert(response?.ok(), 'home page should load');

    await page.waitForFunction(
        () => document.body.innerText.includes('<img src=x onerror='),
        undefined,
        { timeout: 10000 },
    );

    const xssState = await page.evaluate(() => ({
        flag: window.__xss,
        injectedImages: document.querySelectorAll('img[src="x"]').length,
        onerrorElements: document.querySelectorAll('[onerror]').length,
        inlineScripts: Array.from(document.scripts).filter(
            (script) =>
                !script.src &&
                script.type !== 'application/json' &&
                script.type !== 'application/ld+json',
        ).length,
        text: document.body.innerText,
    }));

    assert(xssState.flag === undefined, 'XSS payload must not execute');
    assert(
        xssState.injectedImages === 0,
        'injected img must not be in DOM as HTML',
    );
    assert(
        xssState.onerrorElements === 0,
        'onerror attributes must not exist in DOM',
    );
    assert(
        xssState.inlineScripts === 0,
        'no inline executable script should be rendered',
    );
    assert(
        xssState.text.includes('<script>window.__xss=1</script>'),
        'script payload should be visible as text',
    );
    assert(
        xssState.text.includes('<img src=x onerror="window.__xss=2">'),
        'img payload should be visible as text',
    );
    assert(dialogs.length === 0, 'no alert dialog should be triggered');
    assert(
        pageErrors.length === 0,
        `no page errors expected: ${pageErrors.join('; ')}`,
    );

    await context.close();

    const uncheckedContext = await browser.newContext();
    const uncheckedPage = await uncheckedContext.newPage();
    await uncheckedPage.goto(`${baseUrl}/login`, { waitUntil: 'networkidle' });

    assert(
        (await uncheckedPage.locator('input[name="remember"]').count()) === 0,
        'unchecked remember checkbox must not submit a value',
    );

    await uncheckedPage.fill('#email', 'browser@example.com');
    await uncheckedPage.fill('#password', 'Password123!');
    await Promise.all([
        uncheckedPage.waitForURL(`${baseUrl}/`),
        uncheckedPage.click('[data-test="login-button"]'),
    ]);

    let cookies = await uncheckedContext.cookies();
    assert(
        !cookies.some((cookie) => cookie.name.startsWith('remember_')),
        'unchecked login must not create a remember cookie',
    );
    await uncheckedContext.close();

    const checkedContext = await browser.newContext();
    const checkedPage = await checkedContext.newPage();
    await checkedPage.goto(`${baseUrl}/login`, { waitUntil: 'networkidle' });
    await checkedPage.click('#remember');

    const hiddenInput = checkedPage.locator('input[name="remember"]');
    assert(
        (await hiddenInput.count()) === 1,
        'checked checkbox should submit one hidden value',
    );
    assert(
        (await hiddenInput.inputValue()) === 'on',
        'checked checkbox should submit value on',
    );

    await checkedPage.fill('#email', 'browser@example.com');
    await checkedPage.fill('#password', 'Password123!');
    await Promise.all([
        checkedPage.waitForURL(`${baseUrl}/`),
        checkedPage.click('[data-test="login-button"]'),
    ]);

    cookies = await checkedContext.cookies();
    assert(
        cookies.some((cookie) => cookie.name.startsWith('remember_')),
        'checked login should create a remember cookie',
    );
    await checkedContext.close();

    console.log(
        'Browser security checks passed: XSS escaping after hydration, CSP-compatible page load, remember checkbox.',
    );
} finally {
    if (browser) {
        await browser.close();
    }

    if (serverProcess) {
        const serverPid = serverProcess.pid;

        if (serverPid) {
            try {
                process.kill(-serverPid, 'SIGTERM');
            } catch {
                serverProcess.kill('SIGTERM');
            }
        }
    }

    fs.rmSync(tempDirectory, { recursive: true, force: true });
}
