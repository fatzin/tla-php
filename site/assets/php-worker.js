// Runs one command of TLA-PHP in PHP compiled to WebAssembly, and ends. The page starts a new worker for each run:
// that is what PHP does with a process, and it can be stopped at any moment.
import { init } from './php/php.js';

onmessage = async ({ data: { module, archive, file, code, options } }) => {
    let isOver = false;
    const end = (answer) => {
        if (!isOver) postMessage({ type: 'end', ...answer });
        isOver = true;
    };
    const pass = (type) => {
        const decoder = new TextDecoder();
        return (bytes) => postMessage({ type, text: decoder.decode(bytes, { stream: true }) });
    };
    try {
        const php = await new Promise((resolve, reject) => {
            const runtime = init('WORKER', {
                // Fibers are not in this build: the first one would end PHP. TLA-PHP then runs a process from its start for each step.
                ENV: { TLA_PHP_NO_FIBERS: '1' },
                noInitialRun: true,
                locateFile: (path) => path,
                instantiateWasm: (imports, receive) => {
                    WebAssembly.instantiate(module, imports).then((instance) => receive(instance, module), reject);
                    return {};
                },
                onRuntimeInitialized: () => resolve(runtime),
                onAbort: (reason) => {
                    end({ failure: `PHP ended: ${reason}` });
                    reject(reason);
                },
                onStdout: pass('output'),
                onStderr: pass('progress'),
            });
        });
        const write = (path, text) => {
            php.FS.mkdirTree(path.slice(0, path.lastIndexOf('/')));
            php.FS.writeFile(path, text);
        };
        for (const [path, text] of Object.entries(JSON.parse(new TextDecoder().decode(archive)))) write(`/tla-php/${path}`, text);
        write(`/work/${file}`, code);
        php.FS.chdir('/work');
        write('/tla-php/php.ini', 'display_errors=stderr\nerror_reporting=-1\n');
        for (const word of ['php', '-c', '/tla-php/php.ini', '/tla-php/bin/tla', 'php', file, ...options]) php.ccall('wasm_add_cli_arg', null, ['string'], [word]);
        end({ exit: await php.ccall('run_cli', 'number', [], [], { async: true }) });
    } catch (error) {
        // PHP that calls exit() leaves by an exception, too
        end(error?.name === 'ExitStatus' ? { exit: error.status } : { failure: `PHP ended: ${error?.message ?? error}` });
    }
};
