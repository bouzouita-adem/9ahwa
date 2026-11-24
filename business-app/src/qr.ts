import { clientAppUrl, menuUrl } from './clientMenuUrl'

declare class LocalQRCode {
  constructor(type: number, errorCorrectionLevel: number)
  addData(data: string): void
  make(): void
  getModuleCount(): number
  isDark(row: number, column: number): boolean
}
declare const LocalQRError: { M: number }

const form = document.querySelector('form')!
const address = document.querySelector<HTMLInputElement>('#base')!
const canvas = document.querySelector<HTMLCanvasElement>('#canvas')!
const link = document.querySelector<HTMLParagraphElement>('#link')!
const print = document.querySelector<HTMLButtonElement>('#print')!
const tableToken = new URLSearchParams(location.search).get('t')

function render(event?: SubmitEvent) {
  event?.preventDefault()
  canvas.hidden = true
  print.disabled = true
  try {
    if (!tableToken || !/^[A-Za-z0-9]{48}$/.test(tableToken)) throw new Error('Code table invalide.')
    const url = menuUrl(address.value, tableToken)
    const qr = new LocalQRCode(-1, LocalQRError.M)
    qr.addData(url.href)
    qr.make()

    const size = qr.getModuleCount()
    const scale = 5
    const margin = 4
    const context = canvas.getContext('2d')
    if (!context) throw new Error('Impossible de dessiner le QR code.')
    canvas.width = canvas.height = (size + margin * 2) * scale
    context.fillStyle = 'white'
    context.fillRect(0, 0, canvas.width, canvas.height)
    context.fillStyle = 'black'
    for (let row = 0; row < size; row++) {
      for (let column = 0; column < size; column++) {
        if (qr.isDark(row, column)) context.fillRect((column + margin) * scale, (row + margin) * scale, scale, scale)
      }
    }

    link.textContent = url.href
    canvas.hidden = false
    print.disabled = false
  } catch (error) {
    link.textContent = error instanceof Error ? error.message : 'Impossible de générer le QR code.'
  }
}

address.value = clientAppUrl
form.addEventListener('submit', render)
print.addEventListener('click', () => window.print())
render()
