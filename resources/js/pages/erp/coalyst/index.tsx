import { app as coalystApp, download as coalystDownload } from '@/routes/coalyst';
import { usePage } from '@inertiajs/react';

type PageProps = {
    version: string;
};

/**
 * Where the sales team picks up COAlyst.
 *
 * Three ways in, in the order most people want them: open it now and get on
 * with it, or install it if this is the machine they work from every day.
 */
export default function CoalystIndex() {
    const { version } = usePage<PageProps>().props;

    return (
        <>
            <div className="page-header">
                <h1 className="page-title">COAlyst</h1>
                <span style={{ marginLeft: 'auto', fontSize: 13, color: 'var(--tx-muted)' }}>
                    Version {version}
                </span>
            </div>

            <p style={{ color: 'var(--tx-muted)', fontSize: 13, marginTop: -6, marginBottom: 18, maxWidth: 720 }}>
                Our certificate-of-analysis program. Nothing it does leaves the machine it runs on,
                and it keeps its own certificates, products and customers separately from this
                system.
            </p>

            <div style={{ display: 'grid', gap: 14, gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))' }}>
                <div className="card" style={{ padding: 22 }}>
                    <div style={{ fontSize: 30, marginBottom: 8 }}>🧪</div>
                    <h2 style={{ fontSize: 17, marginBottom: 6 }}>Open it now</h2>
                    <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 16 }}>
                        Runs in this browser, nothing to install. Best for a quick certificate, or for
                        a machine you would rather not install anything on. What you make is kept in
                        this browser on this computer.
                    </p>
                    <a className="btn-primary" href={coalystApp().url} target="_blank" rel="noreferrer">
                        Open COAlyst
                    </a>
                </div>

                <div className="card" style={{ padding: 22 }}>
                    <div style={{ fontSize: 30, marginBottom: 8 }}>💻</div>
                    <h2 style={{ fontSize: 17, marginBottom: 6 }}>Install on Windows</h2>
                    <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 16 }}>
                        For the computer you work from every day. No admin rights needed — it installs
                        for your own account and puts a shortcut on the desktop. The installer is
                        small; it fetches the rest while it runs, so give it a couple of minutes.
                    </p>
                    <a className="btn-secondary" href={coalystDownload('windows').url}>
                        Download the installer
                    </a>
                </div>

                <div className="card" style={{ padding: 22 }}>
                    <div style={{ fontSize: 30, marginBottom: 8 }}>🍎</div>
                    <h2 style={{ fontSize: 17, marginBottom: 6 }}>Install on a Mac</h2>
                    <p style={{ fontSize: 13, color: 'var(--tx-muted)', marginBottom: 16 }}>
                        Apple Silicon and Intel both. Unzip it and read the "Read me" inside first —
                        on recent macOS the build script has to be started from Terminal rather than
                        by double-clicking it.
                    </p>
                    <a className="btn-secondary" href={coalystDownload('mac').url}>
                        Download for Mac
                    </a>
                </div>
            </div>

            <div className="card" style={{ marginTop: 16, padding: 20 }}>
                <h2 style={{ fontSize: 16, marginBottom: 10 }}>Worth knowing before you start</h2>

                <ul style={{ margin: 0, paddingLeft: 22, fontSize: 13, lineHeight: 2, listStyle: 'disc' }}>
                    <li>
                        There is a passcode on first opening. It is in the notes, and you can change
                        it under <strong>Settings &rarr; Security</strong>.
                    </li>
                    <li>
                        <strong>Each copy keeps its own data.</strong> A certificate made on one
                        computer is not on another. To share one list across machines, switch on
                        Cloud Sync under <strong>Settings &rarr; Cloud Sync</strong> — until then
                        nothing leaves the machine.
                    </li>
                    <li>
                        Set up <strong>Settings &rarr; Companies</strong> (logo and signature) and
                        <strong> Page &amp; Margins</strong> first, so printed certificates line up
                        with the letterhead.
                    </li>
                    <li>
                        Use <strong>File &rarr; Backup all data</strong> now and then. It is the only
                        copy.
                    </li>
                    <li>
                        This is separate from the certificates the Laboratory pages issue — those come
                        from our own test results on a batch.
                    </li>
                </ul>

                <a
                    className="btn-xs"
                    style={{ display: 'inline-block', marginTop: 14 }}
                    href={coalystDownload('readme').url}
                >
                    The full notes
                </a>
            </div>
        </>
    );
}
