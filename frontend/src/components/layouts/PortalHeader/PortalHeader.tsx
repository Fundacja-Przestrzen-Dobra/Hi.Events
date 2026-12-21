import classes from "./PortalHeader.module.scss";

const PORTAL_URL = "https://malzenstwo.org";

/**
 * The portal's own header above the public event / organizer pages on zapisy.malzenstwo.org.
 *
 * Hi.Events renders its own sheet + footer (with the required “Powered by Hi.Events”
 * attribution), but it has no portal navigation. Without this bar a visitor coming from
 * malzenstwo.org loses the brand and the way back to the catalogue.
 */
export const PortalHeader = () => (
    <header className={classes.header}>
        <div className={classes.inner}>
            <a
                className={classes.brand}
                href={PORTAL_URL}
                aria-label="Małżeństwo.org — strona główna portalu"
            >
                <span className={classes.brandTitle}>Małżeństwo.org</span>
                <span className={classes.brandSub}>Wsparcie dla relacji</span>
            </a>
            <nav className={classes.nav} aria-label="Menu portalu">
                <a href={`${PORTAL_URL}/wydarzenia`}>Wydarzenia</a>
                <a href={`${PORTAL_URL}/wydarzenia?widok=kalendarz`}>Kalendarz</a>
                <a href={`${PORTAL_URL}/artykuly`}>Baza wiedzy</a>
                <a href={`${PORTAL_URL}/o-platformie`}>O platformie</a>
            </nav>
            <a className={classes.back} href={`${PORTAL_URL}/wydarzenia`}>
                ← Wszystkie wydarzenia
            </a>
        </div>
    </header>
);

export default PortalHeader;
