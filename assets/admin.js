const sidebar = document.getElementById('adminSidebar');
const sidebarToggle = document.getElementById('sidebarToggle');

function setSidebarOpen(open) {
  sidebar.classList.toggle('is-open', open);
  sidebarToggle.setAttribute('aria-expanded', String(open));
}

sidebarToggle.addEventListener('click', () => {
  setSidebarOpen(!sidebar.classList.contains('is-open'));
});

sidebar.querySelectorAll('a[href^="#"]').forEach(link => {
  link.addEventListener('click', () => {
    sidebar.querySelectorAll('.sidebar-link').forEach(item => item.classList.remove('active'));
    link.classList.add('active');
    setSidebarOpen(false);
  });
});

document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
    setSidebarOpen(false);
    sidebarToggle.focus();
  }
});

document.addEventListener('click', event => {
  if (sidebar.classList.contains('is-open') &&
      !sidebar.contains(event.target) &&
      !sidebarToggle.contains(event.target)) {
    setSidebarOpen(false);
  }
});

if('IntersectionObserver' in window){
  const sections=[...sidebar.querySelectorAll('a[href^="#"]')]
    .map(link=>({link,section:document.querySelector(link.getAttribute('href'))}))
    .filter(item=>item.section);
  const observer=new IntersectionObserver(entries=>{
    for(const entry of entries){
      if(!entry.isIntersecting)continue;
      sections.forEach(item=>item.link.classList.toggle('active',item.section===entry.target));
    }
  },{rootMargin:'-18% 0px -72% 0px'});
  sections.forEach(item=>observer.observe(item.section));
}
