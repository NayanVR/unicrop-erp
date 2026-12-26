COAlyst 3.0.0 — Certificate of Analysis software
Unicrop Biochem Private Limited
================================================================

Passcode: 95748     (change it in Settings > Security)


WHAT IS IN THIS FOLDER
----------------------

Windows\
    COAlyst-Setup-3.0.0.exe
    Double-click it. 370 KB — it downloads the 110 MB runtime from
    GitHub during the install, so the heavy part never has to come
    through the chat. No admin rights needed; it installs for your
    user account and makes Start-menu and Desktop shortcuts.
    Takes about two minutes on a normal connection.

macOS\COAlyst-Mac-Installer\
    For Apple Silicon and Intel Macs. Read "Read me.txt" in that
    folder first — on macOS Sequoia you have to start the build
    script from Terminal, not by double-clicking it.

Standalone app\
    COAlyst-3.0.0.html
    The entire program in one file. Open it in Chrome or Edge and it
    works — same features, prints the same, no installation at all.
    Handy for a machine you do not want to install anything on, or
    to try it before installing. Data is kept in that browser only.

Source\
    The Electron project: index.html, main.js, package.json, icons,
    the NSIS installer script, and README.md with build instructions.


WHAT IS NEW IN 3.0
------------------

Dashboard         Four KPI tiles (issued this month, out of spec,
                  awaiting results, expiring in 90 days), a twelve-month
                  line chart with crosshair and tooltip, a top-products
                  bar list, a "needs attention" queue and quick actions.

Light / dark      A three-way control — Light, Dark, Follow system — in
                  the top bar and in Settings. Ctrl+D (Command+D on Mac)
                  toggles it. Light and dark themes are chosen separately.

16 themes         12 light: Aurora, Emerald, Unicrop, Ocean, Sunset,
                  Harvest, Orchid, Graphite, Lagoon, Admiral, Terracotta,
                  Bloom. 4 dark: Midnight, Carbon, Obsidian, Moss.

Proper toggles    Every setting is now a labelled switch with a line of
                  description, not a bare checkbox.

Customer master   Customers with code, address, GST and contact. A
                  certificate can be issued to a customer and the
                  "Issued to" block prints on the COA.

Audit trail       Every create, edit and delete recorded with a
                  field-level diff. The History button on a record opens
                  the timeline; it exports to CSV.

QR verification   A QR code generated inside the app — no internet, no
                  external library — carrying a payload you configure:
                  {COMPANY} {DOCNO} {BATCH} {PRODUCT} {CUSTOMER} {MFG}
                  {EXP} {DATE}. Prints beside the signature or as its
                  own block.

Command palette   Ctrl+K (Command+K). Searches products, certificates,
                  customers, settings pages and actions.

Batch print       Tick the records you want, then print them all as one
                  continuous document or export the selection to CSV.

Test methods      32 seeded methods (IS, AOAC, CIPAC, ASTM and others)
                  with autocomplete on the method field.

Validation        Warns when a batch number already exists for that
                  product, and flags a result outside its specification
                  as you type it.

Carried over from 2.0: 178 product templates across 18 categories,
Firebase cloud sync, multi-company with letterhead details and digital
signature, Word-style margin setup, removable COAlyst watermark,
A4/Letter pagination with repeating headers, specification parser with
unit harmonisation, PDF export.


FIRST THINGS TO SET UP
----------------------
Settings > Companies        your company, logo, signature
Settings > Page & Margins   match your pre-printed letterhead
Settings > Customers        the customers you issue certificates to
Settings > Verification QR  turn the QR block on and set its payload
Settings > Cloud Sync       Firebase keys, to share one live database
                            across all your machines


WHERE THE DATA LIVES
--------------------
Windows   %APPDATA%\COAlyst
macOS     ~/Library/Application Support/COAlyst
Browser   in that browser's storage for the file you opened

Nothing leaves the machine unless Cloud Sync is switched on.
Use File > Backup all data regularly.

Data from version 2.0 is read and upgraded in place — you will not lose
any certificates by installing 3.0 over it.
