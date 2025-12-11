// Dashboard Admin JavaScript
document.addEventListener('DOMContentLoaded', function() {
    const sidebar = document.getElementById('sidebar');
    const toggleBtn = document.getElementById('toggleBtn');
    const contentArea = document.getElementById('contentArea');
    const dropdownToggle = document.getElementById('dropdownToggle');
    const dropdownMenu = document.getElementById('dropdownMenu');
    
    // Toggle sidebar
    toggleBtn.addEventListener('click', function() {
      sidebar.classList.toggle('collapsed');
      
      // Update content area margin
      if (sidebar.classList.contains('collapsed')) {
        contentArea.classList.add('expanded');
      } else {
        contentArea.classList.remove('expanded');
      }
    });
    
    // Dropdown toggle - class-based to allow CSS animation
    dropdownToggle.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      dropdownMenu.classList.toggle('show');
    });
    
    // Close dropdown when clicking outside
    document.addEventListener('click', function(event) {
      if (!dropdownToggle.contains(event.target) && !dropdownMenu.contains(event.target)) {
        dropdownMenu.classList.remove('show');
      }
    });
  
    // Profil Modal functionality
    const profilBtn = document.getElementById('profilBtn');
    const profilModal = document.getElementById('profilModal');
    const closeProfilModal = document.getElementById('closeProfilModal');
  
    profilBtn.addEventListener('click', function(e) {
      e.preventDefault();
      profilModal.classList.add('show');
      dropdownMenu.classList.remove('show');
    });
  
    closeProfilModal.addEventListener('click', function() {
      profilModal.classList.remove('show');
    });
  
    profilModal.addEventListener('click', function(e) {
      if (e.target === profilModal) {
        profilModal.classList.remove('show');
      }
    });
    
    // Mobile sidebar toggle
    if (window.innerWidth <= 768) {
      sidebar.classList.add('collapsed');
      contentArea.classList.add('expanded');
    }
    
    // Handle window resize
    window.addEventListener('resize', function() {
      if (window.innerWidth <= 768) {
        sidebar.classList.add('collapsed');
        contentArea.classList.add('expanded');
      }
    });
    
    // Logout Modal functionality
    const logoutBtn = document.getElementById('logoutBtn');
    const logoutModal = document.getElementById('logoutModal');
    const closeLogoutModal = document.getElementById('closeLogoutModal');
    const cancelLogout = document.getElementById('cancelLogout');
    const confirmLogout = document.getElementById('confirmLogout');
  
    logoutBtn.addEventListener('click', function(e) {
        e.preventDefault();
      logoutModal.classList.add('show');
      dropdownMenu.classList.remove('show');
    });
  
    closeLogoutModal.addEventListener('click', function() {
      logoutModal.classList.remove('show');
    });
  
    cancelLogout.addEventListener('click', function() {
      logoutModal.classList.remove('show');
    });
  
    confirmLogout.addEventListener('click', function() {
      window.location.href = '../Login/login_register.php';
    });
  
    logoutModal.addEventListener('click', function(e) {
      if (e.target === logoutModal) {
        logoutModal.classList.remove('show');
      }
    });
  
    // Navigasi sidebar -> tampilkan section
    const sectionMap = {
      'Dashboard': document.getElementById('section-dashboard'),
      'Peminjaman': document.getElementById('section-peminjaman'),
      'Ruangan': document.getElementById('section-ruangan'),
      'Pengguna': document.getElementById('section-pengguna')
    };
    const sidebarLinks = document.querySelectorAll('.sidebar-buttons .sidebar-btn');
    function showSectionByText(text) {
      Object.values(sectionMap).forEach(sec => sec && (sec.style.display = 'none'));
      const sec = sectionMap[text];
      if (sec) sec.style.display = 'block';
    }
    sidebarLinks.forEach(link => {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        sidebarLinks.forEach(l => l.classList.remove('active'));
        link.classList.add('active');
        const label = link.querySelector('.btn-text')?.textContent?.trim() || '';
        showSectionByText(label);
      });
    });
    // Default: tampilkan Dashboard
    showSectionByText('Dashboard');
    
    // Toggle Add Room Form
    const toggleAddForm = document.getElementById('toggleAddForm');
    const addRoomForm = document.getElementById('addRoomForm');
    const addRoomBtn = document.getElementById('addRoomBtn');
    const editRoomBtn = document.getElementById('editRoomBtn');
    const deleteRoomBtn = document.getElementById('deleteRoomBtn');
    
    if (toggleAddForm && addRoomForm) {
      toggleAddForm.addEventListener('click', function() {
        const isVisible = addRoomForm.style.display !== 'none';
        addRoomForm.style.display = isVisible ? 'none' : 'block';
        
        if (!isVisible) {
          addRoomForm.classList.add('show');
          toggleAddForm.innerHTML = '<i class="fa-solid fa-chevron-up me-2"></i>Tutup Form';
        } else {
          addRoomForm.classList.remove('show');
          toggleAddForm.innerHTML = '<i class="fa-solid fa-chevron-down me-2"></i>Buka Form';
        }
      });
    }
    
    // Reset Form
    const createRoomForm = document.getElementById('createRoomForm');
    
    function resetCreateForm() {
      if (!createRoomForm) return;
      createRoomForm.reset();
      const imagePreview = document.getElementById('imagePreview');
      if (imagePreview) imagePreview.style.display = 'none';
      const hiddenId = createRoomForm.querySelector('input[name="room_id"]');
      if (hiddenId) hiddenId.remove();
      // restore to create mode
      const actionInput = createRoomForm.querySelector('input[name="room_action"]');
      if (actionInput) actionInput.value = 'create';
      if (addRoomBtn) { addRoomBtn.disabled = false; }
      if (editRoomBtn) { editRoomBtn.disabled = true; }
      if (deleteRoomBtn) { deleteRoomBtn.disabled = true; }
    }
    
    // Image Preview
    const roomImageInput = document.getElementById('roomImageInput');
    if (roomImageInput) {
      roomImageInput.addEventListener('change', function(e) {
        const file = e.target.files[0];
        const preview = document.getElementById('imagePreview');
        const previewImg = document.getElementById('previewImg');
        
        if (file && preview && previewImg) {
          const reader = new FileReader();
          reader.onload = function(e) {
            previewImg.src = e.target.result;
            preview.style.display = 'block';
          };
          reader.readAsDataURL(file);
        } else if (preview) {
          preview.style.display = 'none';
        }
      });
    }
    
    // Real-time room name validation
    const roomNameInput = document.querySelector('input[name="name"]');
    if (roomNameInput) {
      let validationTimeout;
      roomNameInput.addEventListener('input', function() {
        clearTimeout(validationTimeout);
        const name = this.value.trim();
        
        if (name.length >= 3) {
          validationTimeout = setTimeout(() => {
            // Check if room name exists
            fetch('dashboard_admin.php', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
              },
              body: `room_action=check_name&name=${encodeURIComponent(name)}`
            })
            .then(response => response.json())
            .then(data => {
              const submitBtn = document.querySelector('button[type="submit"]');
              if (data.exists) {
                this.style.borderColor = '#dc3545';
                if (submitBtn) {
                  submitBtn.disabled = true;
                  submitBtn.title = 'Nama ruangan sudah ada';
                }
              } else {
                this.style.borderColor = '#28a745';
                if (submitBtn) {
                  submitBtn.disabled = false;
                  submitBtn.title = '';
                }
              }
            })
            .catch(error => {
              console.error('Validation error:', error);
            });
          }, 500);
        } else {
          this.style.borderColor = '';
          const submitBtn = document.querySelector('button[type="submit"]');
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.title = '';
          }
        }
      });
    }
    
    // Form Validation & AJAX Submission
    if (createRoomForm) {
      createRoomForm.addEventListener('submit', function(e) {
        e.preventDefault(); // Prevent default form submission
        
        const name = this.querySelector('input[name="name"]').value.trim();
        const capacity = parseInt(this.querySelector('input[name="capacity"]').value);
        const status = this.querySelector('select[name="status"]').value;
        const description = this.querySelector('textarea[name="description"]').value.trim();
        const imageFile = this.querySelector('input[name="image_file"]').files[0];
        
        // Validation
        if (!name || name.length < 3) {
          showToast('error', 'Error!', 'Nama ruangan minimal 3 karakter');
          return false;
        }
        
        if (!capacity || capacity < 1 || capacity > 1000) {
          showToast('error', 'Error!', 'Kapasitas harus antara 1-1000 orang');
          return false;
        }
        
        if (!status) {
          showToast('error', 'Error!', 'Pilih status ruangan');
          return false;
        }
        
        // Show loading state
        const submitBtn = this.querySelector('button[type="submit"]');
        const originalText = submitBtn.innerHTML;
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menyimpan...';
        submitBtn.disabled = true;
        
        // Prepare form data
        const formData = new FormData();
        const modeInput = this.querySelector('input[name="room_action"]');
        const actionMode = modeInput ? modeInput.value : 'create';
        formData.append('room_action', actionMode);
        formData.append('name', name);
        formData.append('capacity', capacity);
        formData.append('status', status);
        formData.append('description', description);
        const editId = this.querySelector('input[name="room_id"]')?.value;
        if (actionMode === 'update' && editId) {
          formData.append('room_id', editId);
        }
        if (imageFile) {
          formData.append('image_file', imageFile);
        }
        
        // Submit via AJAX
        fetch('dashboard_admin.php', {
          method: 'POST',
          body: formData,
          headers: {
            'X-Requested-With': 'XMLHttpRequest'
          }
        })
        .then(response => response.json())
        .then(data => {
          if (data.success) {
            showToast('success', 'Berhasil!', data.message);
            // Reset form
            resetCreateForm();
            // Reload page to show updated data
            setTimeout(() => {
              window.location.reload();
            }, 1500);
          } else {
            showToast('error', 'Error!', data.message);
          }
        })
        .catch(error => {
          console.error('Error:', error);
          showToast('error', 'Error!', 'Terjadi kesalahan saat menyimpan');
        })
        .finally(() => {
          // Reset button state
          submitBtn.innerHTML = originalText;
          submitBtn.disabled = false;
        });
      });
    }
  
    // Hook Edit and Delete buttons
    if (editRoomBtn && createRoomForm) {
      editRoomBtn.addEventListener('click', function() {
        // Trigger submit in update mode
        const modeInput = createRoomForm.querySelector('input[name="room_action"]');
        if (modeInput) modeInput.value = 'update';
        createRoomForm.requestSubmit();
      });
    }
  
    if (deleteRoomBtn) {
      deleteRoomBtn.addEventListener('click', function() {
        const id = createRoomForm?.querySelector('input[name="room_id"]')?.value;
        if (!id) return;
        // open existing modal
        const roomCard = document.querySelector(`[data-room-id="${id}"]`);
        if (roomCard) {
          deleteRoom(id);
        }
      });
    }
  });
  
  // Toggle Edit Form
  function toggleEditForm(roomId) {
    const editForm = document.getElementById('editForm_' + roomId);
    if (editForm) {
      const isVisible = editForm.style.display !== 'none';
      editForm.style.display = isVisible ? 'none' : 'block';
      
      if (!isVisible) {
        // Scroll to form
        editForm.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        
        // Add AJAX submit handler for edit form
        const editFormElement = editForm.querySelector('form');
        if (editFormElement && !editFormElement.hasAttribute('data-ajax-handled')) {
          editFormElement.setAttribute('data-ajax-handled', 'true');
          editFormElement.addEventListener('submit', function(e) {
            e.preventDefault();
            
            const name = this.querySelector('input[name="name"]').value.trim();
            const capacity = parseInt(this.querySelector('input[name="capacity"]').value);
            const status = this.querySelector('select[name="status"]').value;
            const description = this.querySelector('textarea[name="description"]').value.trim();
            const imageFile = this.querySelector('input[name="image_file"]').files[0];
            
            // Validation
            if (!name || name.length < 3) {
              showToast('error', 'Error!', 'Nama ruangan minimal 3 karakter');
              return false;
            }
            
            if (!capacity || capacity < 1 || capacity > 1000) {
              showToast('error', 'Error!', 'Kapasitas harus antara 1-1000 orang');
              return false;
            }
            
            // Show loading state
            const submitBtn = this.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menyimpan...';
            submitBtn.disabled = true;
            
            // Prepare form data
            const formData = new FormData();
            formData.append('room_action', 'update');
            formData.append('room_id', roomId);
            formData.append('name', name);
            formData.append('capacity', capacity);
            formData.append('status', status);
            formData.append('description', description);
            if (imageFile) {
              formData.append('image_file', imageFile);
            }
            
            // Submit via AJAX
            fetch('dashboard_admin.php', {
              method: 'POST',
              body: formData,
              headers: {
                'X-Requested-With': 'XMLHttpRequest'
              }
            })
            .then(response => response.json())
            .then(data => {
              if (data.success) {
                showToast('success', 'Berhasil!', data.message);
                // Hide edit form
                editForm.style.display = 'none';
                // Reload page to show updated data
                setTimeout(() => {
                  window.location.reload();
                }, 1500);
              } else {
                showToast('error', 'Error!', data.message);
              }
            })
            .catch(error => {
              console.error('Error:', error);
              showToast('error', 'Error!', 'Terjadi kesalahan saat menyimpan');
            })
            .finally(() => {
              // Reset button state
              submitBtn.innerHTML = originalText;
              submitBtn.disabled = false;
            });
          });
        }
      }
    }
  }
  
  // View Room Details
  function viewRoomDetails(roomId) {
    // Find room data from the page
    const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
    if (roomCard) {
      const name = roomCard.getAttribute('data-room-name') || 'Ruangan';
      const capacity = roomCard.getAttribute('data-room-capacity') || '0';
      const desc = roomCard.getAttribute('data-room-desc') || '';
      const status = roomCard.getAttribute('data-room-status') || 'available';
      const image = roomCard.getAttribute('data-room-image') || '';
      
      const statusLabel = (status === 'available') ? 'Tersedia' : 
                         (status === 'unavailable') ? 'Tidak Tersedia' : 
                         (status === 'borrowed') ? 'Sedang Dipinjam' : 'Pemeliharaan';
      
      // Update modal content
      const roomTitleEl = document.getElementById('roomTitle');
      const roomMetaEl = document.getElementById('roomMeta');
      const roomDescEl = document.getElementById('roomDesc');
      const roomImageEl = document.getElementById('roomImg');
      
      if (roomTitleEl) roomTitleEl.textContent = name;
      if (roomMetaEl) roomMetaEl.textContent = `Kapasitas ${capacity} | Status: ${statusLabel}`;
      if (roomDescEl) roomDescEl.textContent = desc || 'Tidak ada deskripsi.';
      
      // Show/hide image
      if (roomImageEl) {
        if (image && image.trim() !== '') {
          roomImageEl.src = image;
          roomImageEl.style.display = 'block';
        } else {
          roomImageEl.style.display = 'none';
        }
      }
      
      // Show modal
      const roomDetailModal = document.getElementById('roomDetailModal');
      if (roomDetailModal) {
        roomDetailModal.classList.add('show');
      }
    }
  }
  
  // Select Room Function
  function selectRoom(roomId) {
    // Find room data from the page
    const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
    if (roomCard) {
      const name = roomCard.getAttribute('data-room-name') || 'Ruangan';
      const capacity = roomCard.getAttribute('data-room-capacity') || '0';
      const desc = roomCard.getAttribute('data-room-desc') || '';
      const status = roomCard.getAttribute('data-room-status') || 'available';
      const image = roomCard.getAttribute('data-room-image') || '';
      
      // Fill the add form with selected room data
      const addForm = document.getElementById('createRoomForm');
      if (addForm) {
        addForm.querySelector('input[name="name"]').value = name;
        addForm.querySelector('input[name="capacity"]').value = capacity;
        addForm.querySelector('textarea[name="description"]').value = desc;
        addForm.querySelector('select[name="status"]').value = status;
        
        // Show the form
        const addRoomForm = document.getElementById('addRoomForm');
        if (addRoomForm) {
          addRoomForm.style.display = 'block';
          addRoomForm.classList.add('show');
        }
        
        // Enable edit/delete, disable add
        const editBtn = document.getElementById('editRoomBtn');
        const delBtn = document.getElementById('deleteRoomBtn');
        const addBtn = document.getElementById('addRoomBtn');
        if (editBtn) editBtn.disabled = false;
        if (delBtn) delBtn.disabled = false;
        if (addBtn) addBtn.disabled = true;
        
        // Add hidden field for room ID
        let roomIdInput = addForm.querySelector('input[name="room_id"]');
        if (!roomIdInput) {
          roomIdInput = document.createElement('input');
          roomIdInput.type = 'hidden';
          roomIdInput.name = 'room_id';
          addForm.appendChild(roomIdInput);
        }
        roomIdInput.value = roomId;
        
        // Change form action to update
        addForm.querySelector('input[name="room_action"]').value = 'update';
        
        showToast('success', 'Berhasil!', `Ruangan "${name}" dipilih untuk diedit`);
      }
    }
  }
  
  // Handle Booking Action (Approve/Reject)
  function handleBookingAction(bookingId, action) {
    const actionText = action === 'approve' ? 'menyetujui' : 'menolak';
    const confirmMessage = `Apakah Anda yakin ingin ${actionText} peminjaman ini?`;
    
    if (confirm(confirmMessage)) {
      // Show loading state
      const buttons = document.querySelectorAll(`button[onclick*="${bookingId}"]`);
      buttons.forEach(btn => {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
      });
      
      // Prepare form data
      const formData = new FormData();
      formData.append('booking_action', action);
      formData.append('booking_id', bookingId);
      
      // Submit via AJAX
      fetch('dashboard_admin.php', {
        method: 'POST',
        body: formData,
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        }
      })
      .then(response => response.json())
      .then(data => {
        if (data.success) {
          showToast('success', 'Berhasil!', data.message);
          // Reload page to show updated data
          setTimeout(() => {
            window.location.reload();
          }, 1500);
        } else {
          showToast('error', 'Error!', data.message);
          // Reset button state
          buttons.forEach(btn => {
            btn.disabled = false;
            btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i> Setuju' : '<i class="fa-solid fa-xmark"></i> Tolak';
          });
        }
      })
      .catch(error => {
        console.error('Error:', error);
        showToast('error', 'Error!', 'Terjadi kesalahan saat memproses');
        // Reset button state
        buttons.forEach(btn => {
          btn.disabled = false;
          btn.innerHTML = action === 'approve' ? '<i class="fa-solid fa-check"></i> Setuju' : '<i class="fa-solid fa-xmark"></i> Tolak';
        });
      });
    }
  }
  
  // Delete Room Function
  function deleteRoom(roomId) {
    const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
    const roomName = roomCard ? roomCard.getAttribute('data-room-name') : 'ruangan ini';
    
    const deleteModal = document.getElementById('deleteRoomModal');
    const confirmBtn = document.getElementById('confirmDeleteRoom');
    const roomIdInput = document.getElementById('deleteRoomId');
    
    if (deleteModal && roomIdInput) {
      // Update modal content with room name
      const modalTitle = deleteModal.querySelector('.modal-title');
      const modalDescription = deleteModal.querySelector('.modal-description');
      
      if (modalTitle) {
        modalTitle.textContent = `Konfirmasi Hapus Ruangan "${roomName}"`;
      }
      
      if (modalDescription) {
        modalDescription.innerHTML = `
          <strong>Peringatan:</strong> Tindakan ini tidak dapat dibatalkan. 
          Semua data ruangan <strong>"${roomName}"</strong> akan dihapus secara permanen, 
          termasuk riwayat peminjaman yang terkait.
        `;
      }
      
      roomIdInput.value = roomId;
      deleteModal.classList.add('show');
      
      // Reset confirm button state
      if (confirmBtn) {
        confirmBtn.innerHTML = '<i class="fa-solid fa-trash me-2"></i> Ya, Hapus';
        confirmBtn.disabled = false;
      }
    }
  }
  
  // Upload Room Image Function
  function uploadRoomImage(roomId) {
    const roomCard = document.querySelector(`[data-room-id="${roomId}"]`);
    const roomName = roomCard ? roomCard.getAttribute('data-room-name') : 'ruangan ini';
    
    const uploadModal = document.getElementById('uploadImageModal');
    const uploadTitle = document.getElementById('uploadImageTitle');
    const uploadRoomId = document.getElementById('uploadRoomId');
    const imageFileInput = document.getElementById('imageFileInput');
    const imagePreview = document.getElementById('imagePreview');
    const previewImage = document.getElementById('previewImage');
    const uploadForm = document.getElementById('uploadImageForm');
    
    if (uploadModal && uploadRoomId) {
      // Update modal title with room name
      if (uploadTitle) {
        uploadTitle.textContent = `Upload Gambar - ${roomName}`;
      }
      
      uploadRoomId.value = roomId;
      uploadModal.classList.add('show');
      
      // Reset form
      if (imageFileInput) {
        imageFileInput.value = '';
      }
      if (imagePreview) {
        imagePreview.style.display = 'none';
      }
      
      // Add AJAX submit handler for upload form
      if (uploadForm && !uploadForm.hasAttribute('data-ajax-handled')) {
        uploadForm.setAttribute('data-ajax-handled', 'true');
        uploadForm.addEventListener('submit', function(e) {
          e.preventDefault();
          
          const file = this.querySelector('input[name="image_file"]').files[0];
          if (!file) {
            showToast('error', 'Error!', 'Pilih file gambar terlebih dahulu');
            return false;
          }
          
          // Show loading state
          const submitBtn = this.querySelector('button[type="submit"]');
          const originalText = submitBtn.innerHTML;
          submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Uploading...';
          submitBtn.disabled = true;
          
          // Prepare form data
          const formData = new FormData();
          formData.append('room_action', 'update_image');
          formData.append('room_id', roomId);
          formData.append('image_file', file);
          
          // Submit via AJAX
          fetch('dashboard_admin.php', {
            method: 'POST',
            body: formData,
            headers: {
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
          .then(response => response.json())
          .then(data => {
              if (data.success) {
              showToast('success', 'Berhasil!', data.message);
              // Update card image in-place
              if (data.image_url && data.room_id) {
                const url = (data.image_url.startsWith('http') || data.image_url.startsWith('/')) ? data.image_url : `../${data.image_url}`;
                const card = document.querySelector(`[data-room-id="${data.room_id}"] .room-image`);
                const cardContainer = document.querySelector(`[data-room-id="${data.room_id}"] .room-image-container`);
                if (card) {
                  card.src = url + `?t=${Date.now()}`;
                  card.style.display = 'block';
                }
                if (cardContainer) {
                  const placeholder = cardContainer.querySelector('.no-image-placeholder');
                  if (placeholder) placeholder.style.display = 'none';
                }
              }
              // Close modal without reload
              uploadModal.classList.remove('show');
            } else {
              showToast('error', 'Error!', data.message);
            }
          })
          .catch(error => {
            console.error('Error:', error);
            showToast('error', 'Error!', 'Terjadi kesalahan saat upload');
          })
          .finally(() => {
            // Reset button state
            submitBtn.innerHTML = originalText;
            submitBtn.disabled = false;
          });
        });
      }
    }
  }
  
  // Toast Notification System
  function showToast(type, title, message, duration = 5000) {
    const container = document.getElementById('toastContainer');
    if (!container) return;
    
    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    
    const iconMap = {
      success: 'fa-check',
      error: 'fa-times',
      warning: 'fa-exclamation-triangle',
      info: 'fa-info'
    };
    
    toast.innerHTML = `
      <button class="toast-close" onclick="closeToast(this)">
        <i class="fa-solid fa-times"></i>
      </button>
      <div class="toast-header">
        <div class="toast-icon">
          <i class="fa-solid ${iconMap[type] || 'fa-info'}"></i>
        </div>
        <h6 class="toast-title">${title}</h6>
      </div>
      <p class="toast-message">${message}</p>
    `;
    
    container.appendChild(toast);
    
    // Auto remove after duration
    setTimeout(() => {
      closeToast(toast.querySelector('.toast-close'));
    }, duration);
  }
  
  function closeToast(closeBtn) {
    const toast = closeBtn.closest('.toast');
    if (toast) {
      toast.style.animation = 'slideOutRight 0.3s ease';
      setTimeout(() => {
        if (toast.parentNode) {
          toast.parentNode.removeChild(toast);
        }
      }, 300);
    }
  }
  
  // Enhanced form submission with toast feedback
  document.addEventListener('DOMContentLoaded', function() {
    // Handle form submissions
    const forms = document.querySelectorAll('form[method="post"]');
    forms.forEach(form => {
      form.addEventListener('submit', function(e) {
        const submitBtn = this.querySelector('button[type="submit"]');
        if (submitBtn) {
          const originalText = submitBtn.innerHTML;
          submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Memproses...';
          submitBtn.disabled = true;
          
          // Re-enable button after 3 seconds (fallback)
          setTimeout(() => {
            submitBtn.innerHTML = originalText;
            submitBtn.disabled = false;
          }, 3000);
        }
      });
    });
    
    // Prevent form resubmission on page refresh
    if (window.history.replaceState) {
      window.history.replaceState(null, null, window.location.href);
    }
    
    // Handle browser back/forward buttons
    window.addEventListener('popstate', function(event) {
      // Clear any form data that might cause resubmit
      const forms = document.querySelectorAll('form');
      forms.forEach(form => {
        form.reset();
      });
    });
    
    // Clear form data on page load to prevent resubmit
    window.addEventListener('beforeunload', function() {
      const forms = document.querySelectorAll('form');
      forms.forEach(form => {
        form.reset();
      });
    });
  });
  
  // Handle image preview in upload modal
  const imageFileInput = document.getElementById('imageFileInput');
  if (imageFileInput) {
    imageFileInput.addEventListener('change', function(e) {
      const file = e.target.files[0];
      const preview = document.getElementById('imagePreview');
      const previewImg = document.getElementById('previewImage');
      
      if (file && preview && previewImg) {
        const reader = new FileReader();
        reader.onload = function(e) {
          previewImg.src = e.target.result;
          preview.style.display = 'block';
        };
        reader.readAsDataURL(file);
      } else if (preview) {
        preview.style.display = 'none';
      }
    });
  }
  
  // Handle upload image modal close
  const closeUploadImageModal = document.getElementById('closeUploadImageModal');
  const cancelUploadImage = document.getElementById('cancelUploadImage');
  const uploadImageModal = document.getElementById('uploadImageModal');
  
  if (closeUploadImageModal) {
    closeUploadImageModal.addEventListener('click', function() {
      uploadImageModal.classList.remove('show');
    });
  }
  
  if (cancelUploadImage) {
    cancelUploadImage.addEventListener('click', function() {
      uploadImageModal.classList.remove('show');
    });
  }
  
  if (uploadImageModal) {
    uploadImageModal.addEventListener('click', function(e) {
      if (e.target === uploadImageModal) {
        uploadImageModal.classList.remove('show');
      }
    });
  }
  
  // Handle delete room modal close
  const closeDeleteRoomModal = document.getElementById('closeDeleteRoomModal');
  const cancelDeleteRoom = document.getElementById('cancelDeleteRoom');
  const deleteRoomModal = document.getElementById('deleteRoomModal');
  
  if (closeDeleteRoomModal) {
    closeDeleteRoomModal.addEventListener('click', function() {
      deleteRoomModal.classList.remove('show');
    });
  }
  
  if (cancelDeleteRoom) {
    cancelDeleteRoom.addEventListener('click', function() {
      deleteRoomModal.classList.remove('show');
    });
  }
  
  if (deleteRoomModal) {
    deleteRoomModal.addEventListener('click', function(e) {
      if (e.target === deleteRoomModal) {
        deleteRoomModal.classList.remove('show');
      }
    });
  }
  
  // Handle delete room confirmation
  const confirmDeleteRoom = document.getElementById('confirmDeleteRoom');
  if (confirmDeleteRoom) {
    confirmDeleteRoom.addEventListener('click', function() {
      const roomId = document.getElementById('deleteRoomId').value;
      
      // Show loading state
      const originalText = this.innerHTML;
      this.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i>Menghapus...';
      this.disabled = true;
      
      // Prepare form data
      const formData = new FormData();
      formData.append('room_action', 'delete');
      formData.append('room_id', roomId);
      
      // Submit via AJAX
      fetch('dashboard_admin.php', {
        method: 'POST',
        body: formData,
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        }
      })
      .then(response => response.json())
      .then(data => {
        if (data.success) {
          showToast('success', 'Berhasil!', data.message);
          // Close modal
          deleteRoomModal.classList.remove('show');
          // Reload page to show updated data
          setTimeout(() => {
            window.location.reload();
          }, 1500);
        } else {
          showToast('error', 'Error!', data.message);
        }
      })
      .catch(error => {
        console.error('Error:', error);
        showToast('error', 'Error!', 'Terjadi kesalahan saat menghapus');
      })
      .finally(() => {
        // Reset button state
        this.innerHTML = originalText;
        this.disabled = false;
      });
    });
  }
  