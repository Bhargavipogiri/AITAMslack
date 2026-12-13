
<?php
if (!isset($platformSettings) || !is_array($platformSettings)) {
    require_once __DIR__ . '/admin/includes/platform-settings.php';
}

$footerSupportEmail = trim((string)($platformSettings['support_email'] ?? ''));
if ($footerSupportEmail === '') {
    $footerSupportEmail = 'aitamslack2000@gmail.com';
}
$footerSupportEmail = htmlspecialchars($footerSupportEmail, ENT_QUOTES, 'UTF-8');

$footerInAdmin = (basename(dirname($_SERVER['SCRIPT_NAME'] ?? '')) === 'admin');
$footerRoot = $footerInAdmin ? '../' : '';
?>

</main>

<footer class="site-footer" id="campus-updates">

    <div class="footer-container">

        <!-- BRAND AND COLLEGE ADDRESS -->
        <div class="footer-brand">

            <a class="footer-brand-link" href="<?= $footerRoot ?>index.php">

                <img src="https://adityatekkali.edu.in/ahlaad2k26/aitamsinglelogo.png"
                    alt="AITAM College Logo"
                    class="footer-logo"
                >

                <span class="footer-brand-name">AITAM-SLACK</span>

            </a>

            <p class="footer-address">
                Aditya Institute of Technology and Management<br>
                K. Kotturu, Tekkali,<br>
                Srikakulam District, Andhra Pradesh - 532 201.
            </p>

        </div>

        <!-- QUICK LINKS -->
        <div class="footer-column">

            <h3>Quick Links</h3>

            <div class="footer-links">

                <div>
                    <a href="<?= $footerRoot ?>index.php">Home</a>
                    <a href="<?= $footerRoot ?>question-history.php">Questions</a>
                    <a href="<?= $footerRoot ?>events.php">Events</a>
                    <a href="<?= $footerRoot ?>leaderboard.php">Leaderboard</a>
                </div>

                <div>
                    
                    <a href="<?= $footerRoot ?>report.php">Report</a>
                    <a href="<?= $footerRoot ?>terms.php">Terms and Conditions</a>
                    <a href="<?= $footerRoot ?>about.php">About</a>
                </div>
            </div>

        </div>

        <!-- ABOUT AITAM COLLEGE -->
        <div class="footer-column footer-about">

            <h3>About AITAM College</h3>

            <p>
                Sri Aditya Educational Society (ESTD-2001) started
                a Technical Institution to impart the highest
                quality education and standards in the North
                Coastal region of Andhra Pradesh.
            </p>

            <a
                href="https://adityatekkali.edu.in/newsite/aitam/about.php"
                target="_blank"
                rel="noopener noreferrer"
                class="college-link"
            >
                Know More About AITAM →
            </a>

        </div>

        <!-- CONTACT US -->
        <div class="footer-column footer-contact">

            <h3>Contact Us</h3>

            <span class="contact-heading">Email</span>

            <a href="mailto:<?= $footerSupportEmail ?>">
                <?= $footerSupportEmail ?>
            </a>

            <span class="contact-heading">Support</span>

            <a href="<?= $footerRoot ?>report.php">
                Report an Issue
            </a>

        </div>

    </div>

    <!-- FOOTER BOTTOM -->
    <div class="footer-bottom">

        <span>© <?= date('Y') ?> AITAM-SLACK</span>

        <div class="footer-developed">
            <span class="footer-developed-prefix">Developed By</span>
            <div class="csm-dept-section">
                <strong class="csm-dept-label">CSM Department</strong>
                <a class="csm-developers-link" id="csmDevelopersLink" href="<?= $footerRoot ?>developers.php">
                    View All Developers <span aria-hidden="true">→</span>
                </a>
            </div>
        </div>

        <span>Built for a more connected campus.</span>

    </div>

</footer>

<style>

/* =====================================
   FOOTER MAIN
===================================== */

.site-footer,
.site-footer * {
    box-sizing: border-box;
}

.site-footer {
    width: 100%;
    margin: 0;
    padding: 48px 0 0;
    clear: both;
    position: relative;
    isolation: isolate;
    flex-shrink: 0;

    background: #0f2854 !important;
    background-image: none !important;

    color: #ffffff !important;
    font-family: var(--font-family-base, Arial, sans-serif);
}

/* =====================================
   MAIN CONTAINER
===================================== */

.footer-container {
    width: 100%;
    max-width: 1500px;
    min-height: 230px;

    margin: 0 auto;
    padding: 20px 6% 42px;

    display: grid;

    grid-template-columns: 1.25fr 1fr 1.25fr 0.9fr;

    column-gap: 35px;

    /* Vertically center all footer sections */
    align-items: center;
}

/* =====================================
   BRAND AND LOGO
===================================== */

.footer-brand {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
}

.site-footer .footer-brand {
    margin: 0;
}

.footer-brand-link {
    display: flex;
    align-items: center;
    gap: 12px;

    text-decoration: none;
    color: #ffffff !important;
}

.footer-logo {
    width: 60px;
    height: 60px;

    object-fit: contain;
    border-radius: 50%;
    background: var(--color-white, #ffffff);

    flex-shrink: 0;
}

.site-footer .footer-brand .footer-logo {
    width: 45px;
    height: 45px;
    padding: 3px;
    background: #ffffff;
}

.footer-brand-name {
    color: #ffffff !important;
    font-size: 18px;
    font-weight: 700;
    white-space: nowrap;
}

.footer-address {
    margin: 18px 0 0;

    color: #ffffff !important;
    font-size: 13px;
    font-weight: 400;
    line-height: 1.8;
}

/* =====================================
   FOOTER COLUMNS
===================================== */

.footer-column {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;

    min-height: 175px;
}

.footer-column h3 {
    margin: 0 0 20px;

    color: #ffffff !important;
    font-size: 17px;
    font-weight: 700;
    line-height: 1.4;

    background: none !important;
    background-image: none !important;
}

/* =====================================
   QUICK LINKS
===================================== */

.footer-links {
    display: grid;
    grid-template-columns: 1fr 1fr;
    column-gap: 22px;
}

.footer-links div {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
}

.footer-column a,
.footer-column span {
    color: #ffffff !important;
    font-size: 13px;
    font-weight: 400;
    line-height: 1.7;
    text-decoration: none;
}

.footer-links a,
.footer-contact a {
    transition: opacity 0.2s ease;
}

.footer-links a:hover,
.footer-contact a:hover,
.college-link:hover {
    opacity: 0.75;
}

.site-footer .footer-links a:hover {
    color: #4988C4 !important;
    -webkit-text-fill-color: #c4e0fa !important;
    opacity: 1;
}

/* =====================================
   ABOUT AITAM
===================================== */

.footer-about p {
    max-width: 310px;

    margin: 0 0 13px;

    color: #ffffff !important;
    font-size: 13px;
    font-weight: 400;
    line-height: 1.8;
}

.footer-about .college-link {
    color: #ffffff !important;
    font-size: 12px;
    font-weight: 600;
}
.site-footer .college-link:hover {
    color: #4988C4 !important;
    -webkit-text-fill-color: #c4e0fa !important;
    opacity: 1;
}

/* =====================================
   CONTACT US
===================================== */

.footer-contact .contact-heading {
    margin: 0 0 5px;

    color: #ffffff !important;
    font-size: 13px;
    font-weight: 600;
}

.footer-contact a {
    margin-bottom: 15px;
    overflow-wrap: anywhere;
}
.site-footer .footer-contact a:hover {
    color: #4988C4 !important;
    -webkit-text-fill-color: #c4e0fa !important;
    opacity: 1;
}


/* =====================================
   FOOTER BOTTOM
===================================== */

.footer-bottom {
    width: 100%;
    min-height: 55px;

    padding: 15px 6%;

    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 15px;

    background: #0b2147 !important;
    background-image: none !important;

    border-top: 1px solid rgba(255, 255, 255, 0.15);

    color: #ffffff !important;
    font-size: 12px;
    font-weight: 400;
}

.footer-developed strong {
    color: #ffffff !important;
    font-weight: 700;
}

.footer-developed {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 24px;
    white-space: nowrap;
}

.footer-developed-prefix {
    white-space: nowrap;
}

.csm-dept-section {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
}

.csm-dept-label {
    color: #ffffff !important;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.2;
}

.csm-developers-link {
    position: absolute;
    left: 50%;
    bottom: 100%;
    z-index: 2;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 32px;
    padding: 7px 12px;
    border: 1px solid rgba(196, 224, 250, 0.42);
    border-radius: 6px;
    background: #4988C4;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.22);
    opacity: 0;
    transform: translate(-50%, 6px);
    pointer-events: none;
    color: #ffffff !important;
    font-size: 11px;
    font-weight: 600;
    line-height: 1.2;
    text-decoration: none;
    white-space: nowrap;
    transition:
        opacity 0.25s ease,
        transform 0.25s ease;
}

.csm-dept-section:hover .csm-developers-link {
    opacity: 1;
    transform: translate(-50%, 0);
    pointer-events: auto;
}

/* =====================================
   REMOVE GRADIENTS
===================================== */

.site-footer,
.site-footer *,
.site-footer *::before,
.site-footer *::after {
    background-image: none !important;
    -webkit-text-fill-color: #ffffff !important;
}

.site-footer {
    background-color: #0f2854 !important;
}

.site-footer .footer-bottom {
    background-color: #0b2147 !important;
}


/* =====================================
   TABLET RESPONSIVE
===================================== */

@media (max-width: 1000px) {

    .footer-container {
        grid-template-columns: 1fr 1fr;
        min-height: auto;

        column-gap: 35px;
        row-gap: 35px;

        padding: 30px 6% 40px;
    }

    .footer-column {
        min-height: 160px;
    }

}

/* =====================================
   MOBILE RESPONSIVE
===================================== */

@media (max-width: 600px) {

    .site-footer {
        padding-top: 25px;
    }

    .footer-container {
        grid-template-columns: 1fr 1fr;

        padding: 25px 20px 35px;

        column-gap: 16px;
        row-gap: 30px;
    }

    .footer-column {
        min-height: auto;
    }

    .footer-logo {
        width: 48px;
        height: 48px;
    }

    .site-footer .footer-brand .footer-logo {
        width: 45px;
        height: 45px;
    }

    .footer-brand-name {
        font-size: 15px;
    }

    .footer-address {
        font-size: 12px;
    }

    .footer-column h3 {
        font-size: 15px;
        margin-bottom: 12px;
    }

    .footer-column a,
    .footer-column span,
    .footer-about p {
        font-size: 12px;
    }

    .footer-about .college-link {
        font-size: 11px;
    }

    .footer-links {
        column-gap: 12px;
    }

    .footer-links div {
        gap: 8px;
    }

    .footer-bottom {
        padding: 14px 15px;

        flex-direction: column;
        text-align: center;
        gap: 8px;

        font-size: 11px;
    }

    .footer-developed {
        min-height: 24px;
        white-space: normal;
    }

    .csm-developers-link {
        max-width: calc(100vw - 40px);
    }

}

/* =====================================
   SMALL MOBILE
===================================== */

@media (max-width: 380px) {

    .footer-container {
        grid-template-columns: 1fr;
    }

}

</style>

<script src="<?= $footerRoot ?>assets/app.js"></script>

</body>
</html>
