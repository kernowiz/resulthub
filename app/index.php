<?php
require 'config.php';
$t0 = microtime(true);
page_header('Check your result');
?>
<section class="card">
  <h1>Semester 5 Results are out!</h1>
  <p>Enter your register number to view your grade sheet.</p>
  <form action="result.php" method="get">
    <input name="reg" placeholder="e.g. 24ADS00042" maxlength="10" required>
    <button>View Result</button>
  </form>
  <p class="muted">No register number? <a href="result.php?reg=random">Show me a random student's result →</a></p>
</section>
<?php page_footer($t0); ?>
