<?php
require_once __DIR__ . '/includes/bootstrap.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>About - College Connect</title>

    <link rel="stylesheet" href="assets/css/about.css">
    <script src="https://unpkg.com/lucide@latest"></script>
</head>
<body>
<?php include 'nav.php'; ?>

<main class="about-page">

    <!-- HERO SECTION -->
    <section class="about-hero">
        <div class="hero-content">
            <span class="about-badge">
                <i data-lucide="info"></i>
                About Us
            </span>

            <h1>A Connected Space<br>for College Communication</h1>

            <p>
                Learn about our platform, our purpose, and how we're
                building a more connected college community.
            </p>

            <div class="hero-line"></div>
        </div>

        <div class="hero-illustration">
            <img src="assets/images/aitam-logo.jpeg"
                 alt="AITAM Silver Jubilee 25 Years"
                 class="hero-image">
            <div class="hero-circle circle1"></div>
            <div class="hero-circle circle2"></div>

            <div class="speech-bubble bubble1">
                <i data-lucide="message-circle"></i>
            </div>

            <div class="speech-bubble bubble2">
                <i data-lucide="lightbulb"></i>
            </div>

            <div class="student student1">
                <i data-lucide="graduation-cap"></i>
            </div>

            <div class="student student2">
                <i data-lucide="users-round"></i>
            </div>

            <div class="student student3">
                <i data-lucide="laptop"></i>
            </div>
        </div>
    </section>

    <!-- ABOUT PLATFORM -->
    <section class="about-platform section-container">

        <div class="about-text">
            <span class="section-line"></span>

            <h2>About the Platform</h2>

            <h3>
                A connected space for college communication
                and knowledge sharing.
            </h3>

            <p>
                Our platform is a college-focused communication website
                designed to bring students together in one digital space.
                It provides an environment where students can share
                information, discuss college-related topics, exchange
                knowledge, and help one another by answering questions
                and resolving doubts.
            </p>
        </div>

        <div class="platform-illustration">

            <div class="laptop">

                <div class="laptop-screen">

                    <div class="chat-sidebar">
                        <h4>College Connect</h4>
                        <span># general</span>
                        <span># doubts</span>
                        <span># academics</span>
                        <span># campus-life</span>
                        <span># events</span>
                    </div>

                    <div class="chat-content">

                        <div class="chat-message">
                            <div class="avatar">A</div>
                            <div>
                                <span class="chat-bar long"></span>
                                <span class="chat-bar medium"></span>
                            </div>
                        </div>

                        <div class="chat-message">
                            <div class="avatar">S</div>
                            <div>
                                <span class="chat-bar medium"></span>
                                <span class="chat-bar short"></span>
                            </div>
                        </div>

                        <div class="chat-message">
                            <div class="avatar">R</div>
                            <div>
                                <span class="chat-bar long"></span>
                                <span class="chat-bar medium"></span>
                            </div>
                        </div>

                    </div>
                </div>

                <div class="laptop-base"></div>
            </div>

            <div class="education-bubble">
                <i data-lucide="graduation-cap"></i>
            </div>

            <div class="plant-decoration">
                <i data-lucide="leaf"></i>
            </div>

        </div>
    </section>


    <!-- PURPOSE -->
    <section class="purpose-section section-container">

        <div class="purpose-icon">
            <i data-lucide="target"></i>
        </div>

        <div class="purpose-content">
            <h2>Our Purpose</h2>

            <p>
                The platform was developed to make college-related
                information easier to access and communication easier
                among students. Instead of depending entirely on personal
                contacts or scattered messaging groups, users can
                interact through a common platform where questions,
                discussions, and useful answers can be shared and accessed.
            </p>
        </div>

</section>


    <!-- WHY PLATFORM -->
    <section class="why-section section-container">

        <div class="why-text">
            <span class="section-line"></span>

            <h2>Why This Platform Was Created</h2>

            <p>
                In college, students often have doubts about academics,
                campus activities, procedures, events, and other
                college-related matters. Finding someone available
                who knows the answer can sometimes be difficult.

                This platform addresses that gap by creating a shared
                space where students can ask questions and other
                knowledgeable members can respond whenever they
                are available.
            </p>
        </div>

        <div class="why-illustration">

            <div class="question-bubble">
                <i data-lucide="help-circle"></i>
            </div>

            <div class="thinking-student">
                <i data-lucide="user-round"></i>
            </div>

            <div class="help-message">
                <span>Ask.</span>
                <span>Get Help.</span>
                <span>Share Knowledge.</span>
            </div>

        </div>

    </section>


    <!-- HOW IT WORKS -->
    <section class="how-section section-container">

        <span class="section-line"></span>

        <h2>How the Platform Works</h2>

        <div class="how-cards">

            <div class="how-card">
                <div class="how-icon">
                    <i data-lucide="message-square"></i>
                </div>

                <h3>Question Sharing</h3>

                <p>Post your doubts and college-related queries.</p>
            </div>

            <div class="arrow">
                <i data-lucide="chevron-right"></i>
            </div>

            <div class="how-card">
                <div class="how-icon">
                    <i data-lucide="users-round"></i>
                </div>

                <h3>Community Responses</h3>

                <p>Get answers from fellow students.</p>
            </div>

            <div class="arrow">
                <i data-lucide="chevron-right"></i>
            </div>

            <div class="how-card">
                <div class="how-icon">
                    <i data-lucide="book-open"></i>
                </div>

                <h3>Knowledge Exchange</h3>

                <p>Share useful information and experiences.</p>
            </div>

            <div class="arrow">
                <i data-lucide="chevron-right"></i>
            </div>

            <div class="how-card">
                <div class="how-icon">
                    <i data-lucide="grid-2x2"></i>
                </div>

                <h3>Organized Discussions</h3>

                <p>Explore topics through channels.</p>
            </div>

            <div class="arrow">
                <i data-lucide="chevron-right"></i>
            </div>

            <div class="how-card">
                <div class="how-icon">
                    <i data-lucide="lock"></i>
                </div>

                <h3>Direct Communication</h3>

                <p>Connect privately when needed.</p>
            </div>

        </div>

    </section>


    <!-- COMMUNITY AND VISION -->
    <section class="community-section section-container">

        <div class="community-illustration">

            <div class="college-building">
                <i data-lucide="building-2"></i>
            </div>

            <div class="community-students">
                <i data-lucide="users-round"></i>
            </div>

        </div>

        <div class="community-content">
            <h3>Our Community &amp; Vision</h3>

            <p>
                The platform is built around the idea of shared knowledge.
                Every user can be both a learner and a contributor —
                someone who asks questions when they need help and
                someone who offers answers when they have the knowledge
                or time to help another person.
            </p>
        </div>

        <div class="vision-content">
            <div class="vision-icon">
                <i data-lucide="telescope"></i>
            </div>

            <h3>Our Vision</h3>

            <p>
                To build a connected college community where sharing
                information, seeking guidance, and resolving doubts
                becomes easier through collaboration.
            </p>
        </div>

    </section>

</main>

<?php include 'footer.php'; ?>

<script>
    lucide.createIcons();
</script>

</body>
</html>