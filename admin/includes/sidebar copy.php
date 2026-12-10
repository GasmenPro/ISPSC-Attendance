<!-- includes/sidebar -->
<?php
// Get user role from database
$userid = $_SESSION['user_id'];
$query = mysqli_query($conn, "SELECT role FROM users WHERE id='$userid'");
$result = mysqli_fetch_array($query);
$userRole = $result['role'];


?>

<div class="sidebar bg-dark text-white vh-120 overflow-auto position-fixed 
    <?php
    // Always collapse on mobile by default
    if (isset($_SERVER['HTTP_USER_AGENT']) && preg_match('/(android|iphone|ipad|mobile)/i', $_SERVER['HTTP_USER_AGENT'])) {
      echo 'collapsed';
    }
    ?>" id="sidebarMenu">
  <div class="p-3">
    <div class="d-flex align-items-center mb-3">
      <!-- <i class="bi bi-scissors fs-4 me-2 text-primary"></i> -->
      <h5 class="text-white fw-bold mb-0">Grading System</h5>
    </div>
    <hr class="text-secondary mt-2 mb-4">
    <ul class="nav nav-pills flex-column mb-auto">

      <li class="nav-item mb-1">
        <a href="dashboard" class="nav-link text-white">
          <i class="bi bi-speedometer2 me-2"></i>
          <span>Dashboard</span>
        </a>
      </li>

      <li class="nav-item mb-1">
        <a href="add_subject" class="nav-link text-white">
          <i class="fas fa-book me-2"></i>
          <span>Subjects</span>
        </a>
      </li>

      <li class="nav-item mb-1">
        <a href="upload_grades" class="nav-link text-white">
          <i class="fas fa-upload me-2"></i>
          <span>Upload Grades</span>
        </a>
      </li>

      <li class="nav-item mb-1">
        <a href="add_student" class="nav-link text-white">
          <i class="fas fa-user-graduate me-2"></i>
          <span>Manage Students</span>
        </a>
      </li>

      <!-- <li class="nav-item mb-1">
        <a href="batch_upload" class="nav-link text-white">
          <i class="fas fa-file-import me-2"></i>
          <span>Grade Updates </span>
        </a>
      </li> -->

      <li class="nav-item mb-1">
        <a href="grade_search" class="nav-link text-white">
          <i class="fas fa-search me-2"></i>
          <span>Grade Search</span>
        </a>
      </li>

      <!-- <li class="nav-item mb-1">
        <a href="bulk_student_upload" class="nav-link text-white">
          <i class="fas fa-users me-2"></i>
          <span>Bulk Student Upload</span>
        </a>
      </li> -->


      <!-- 
      <li class="my-1">
        <a href="customer-list" class="nav-link text-white">
          <i class="bi bi-people me-2"></i>
          <span>Assign Staff</span>
        </a>
      </li> -->


      <!-- INVENTORY SYSTEM -->

      <li class="nav-item mb-1">
        <a class="nav-link text-white d-flex justify-content-between align-items-center" data-bs-toggle="collapse"
          href="#inventoryCollapse" role="button" aria-expanded="false" aria-controls="inventoryCollapse">
          <span><i class="bi bi-box me-2"></i>Uploads</span>
          <i class="bi bi-chevron-down small"></i>
        </a>
        <div class="collapse" id="inventoryCollapse">
          <ul class="list-unstyled ps-4">
            <li class="my-1">
              <a href="inventory/index" class="nav-link text-white d-flex align-items-center">
                <i class="bi bi-upc-scan me-2"></i> Grade Updates
              </a>
            </li>
            <li class="my-1">
              <a href="inventory/index" class="nav-link text-white d-flex align-items-center">
                <i class="bi bi-upc-scan me-2"></i> Bulk Student Upload
              </a>
            </li>

          </ul>
        </div>
      </li>


      <!-- <li class="nav-item mb-1">
        <a href="invoices" class="nav-link text-white">
          <i class="bi bi-receipt me-2"></i>
          <span>Invoices</span>
        </a>
      </li> -->

    </ul>
  </div>
</div>

<script>
  // Simple active page highlighting - add this at the bottom of your sidebar
  document.addEventListener('DOMContentLoaded', function () {
    // Get current page URL
    const currentPage = window.location.pathname.split('/').pop();

    // Find all nav links in sidebar
    const navLinks = document.querySelectorAll('#sidebarMenu .nav-link');

    // Check each link
    navLinks.forEach(link => {
      const linkHref = link.getAttribute('href');

      // Check if this link matches current page
      if (linkHref === currentPage) {
        // Highlight the link
        link.classList.add('active');

        // If it's inside a collapse, open the parent collapse
        const parentCollapse = link.closest('.collapse');
        if (parentCollapse) {
          const collapseId = parentCollapse.id;
          const trigger = document.querySelector(`[href="#${collapseId}"]`);
          if (trigger) {
            // Initialize collapse if Bootstrap is available
            if (typeof bootstrap !== 'undefined' && bootstrap.Collapse) {
              new bootstrap.Collapse(parentCollapse, { toggle: false }).show();
            } else {
              // Fallback if Bootstrap not loaded
              parentCollapse.classList.add('show');
            }
            trigger.setAttribute('aria-expanded', 'true');
          }
        }
      }
    });
  });
</script>