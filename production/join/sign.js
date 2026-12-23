const qr=qrcode(0,'M'),box=document.querySelector('#qr')
qr.addData(box.dataset.url)
qr.make()
box.innerHTML=qr.createImgTag(8,32)
const download=document.createElement('a')
download.href=box.firstChild.src
download.download='shop-signup.gif'
download.textContent='Download QR code'
box.after(download)
document.querySelector('#print').onclick=()=>window.print()
